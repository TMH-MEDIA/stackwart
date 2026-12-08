<?php

declare(strict_types=1);

namespace App\Registry;

/**
 * Talks to a container registry's HTTP API (v2) directly, without the Docker
 * daemon. Two jobs:
 *
 *  1. Cheap "what is the current digest of this tag" lookups (a HEAD request,
 *     which unlike a pull neither downloads anything nor counts against
 *     Docker Hub's anonymous pull rate limit) - this is what makes a real
 *     `monitor` policy possible.
 *  2. A fallback image download for machines where `docker pull` of larger
 *     images fails reproducibly with "tls: bad record MAC" (Docker Desktop's
 *     internal pull proxy) while plain HTTPS from inside a container works
 *     fine. Downloads blob by blob, resumed
 *     via HTTP Range on connection errors, every blob sha256-verified, written
 *     as an OCI image layout that `docker load` imports with the original
 *     manifest bytes (so the digest stays identical).
 */
final class RegistryClient
{
    private const ACCEPT = [
        'application/vnd.oci.image.index.v1+json',
        'application/vnd.docker.distribution.manifest.list.v2+json',
        'application/vnd.oci.image.manifest.v1+json',
        'application/vnd.docker.distribution.manifest.v2+json',
    ];

    private const INDEX_TYPES = [
        'application/vnd.oci.image.index.v1+json',
        'application/vnd.docker.distribution.manifest.list.v2+json',
    ];

    /** @var array<string, string> bearer tokens keyed by "apiHost|repository" */
    private array $tokens = [];

    public function __construct(
        private readonly int $timeoutSeconds = 60,
        private readonly ?\Closure $log = null,
    ) {
    }

    /**
     * Digest of whatever the reference currently points to (the image index
     * for multi-arch images). HEAD only - nothing is downloaded.
     */
    public function topDigest(ImageReference $ref): string
    {
        $url = $this->manifestUrl($ref, $ref->manifestReference());
        [$status, $headers] = $this->authedRequest($ref, $url, ['Accept' => implode(', ', self::ACCEPT)], method: 'HEAD');

        if ($status === 200 && isset($headers['docker-content-digest'])) {
            return $headers['docker-content-digest'];
        }
        if ($status >= 400 && $status !== 405) {
            throw new RegistryException("registry returned {$status} for {$ref->canonicalName()}", $status);
        }

        // registry without HEAD / Docker-Content-Digest support: GET and hash
        [$raw] = $this->fetchManifest($ref, $ref->manifestReference());

        return 'sha256:' . hash('sha256', $raw);
    }

    /**
     * Digest of the platform-specific manifest (differs from topDigest() for
     * multi-arch images, whose tag points at an index).
     */
    public function platformDigest(ImageReference $ref, string $platform): string
    {
        [$raw, $ctype] = $this->fetchManifest($ref, $ref->manifestReference());
        if (!in_array($ctype, self::INDEX_TYPES, true)) {
            return 'sha256:' . hash('sha256', $raw);
        }

        return $this->pickPlatform(json_decode($raw, true, flags: JSON_THROW_ON_ERROR), $platform)['digest'];
    }

    /**
     * When the image was built (from its config: a few KB, no layers). For
     * release builds that is the day the version came out - what the waiting
     * periods are measured from.
     *
     * @return int|null unix time, null if the image does not say
     */
    public function imageCreated(ImageReference $ref, string $platform): ?int
    {
        [$raw, $ctype] = $this->fetchManifest($ref, $ref->manifestReference());
        if (in_array($ctype, self::INDEX_TYPES, true)) {
            $descriptor = $this->pickPlatform(json_decode($raw, true, flags: JSON_THROW_ON_ERROR), $platform);
            [$raw] = $this->fetchManifest($ref, $descriptor['digest']);
        }

        $configDigest = json_decode($raw, true, flags: JSON_THROW_ON_ERROR)['config']['digest'] ?? null;
        if (!is_string($configDigest)) {
            return null;
        }

        [$status, , $body] = $this->authedRequest($ref, "https://{$ref->apiHost}/v2/{$ref->repository}/blobs/{$configDigest}", ['Accept' => 'application/json']);
        if ($status !== 200) {
            return null;
        }

        $created = json_decode($body, true)['created'] ?? null;
        $time = is_string($created) ? strtotime($created) : false;

        return $time === false ? null : $time;
    }

    /**
     * Downloads the image into $outDir as an OCI image layout. Returns the
     * platform manifest digest.
     */
    public function download(ImageReference $ref, string $platform, string $outDir): string
    {
        [$raw, $ctype] = $this->fetchManifest($ref, $ref->manifestReference());
        if (in_array($ctype, self::INDEX_TYPES, true)) {
            $descriptor = $this->pickPlatform(json_decode($raw, true, flags: JSON_THROW_ON_ERROR), $platform);
            [$raw, $ctype] = $this->fetchManifest($ref, $descriptor['digest']);
        }

        $digest = 'sha256:' . hash('sha256', $raw);
        $blobDir = $outDir . '/blobs/sha256';
        if (!is_dir($blobDir) && !mkdir($blobDir, 0777, true) && !is_dir($blobDir)) {
            throw new RegistryException("cannot create {$blobDir}");
        }
        file_put_contents($this->blobPath($outDir, $digest), $raw);

        $manifest = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $this->say("Manifest {$digest}, " . count($manifest['layers']) . ' Layer');
        foreach ([$manifest['config'], ...$manifest['layers']] as $blob) {
            $this->downloadBlob($ref, $blob['digest'], (int) $blob['size'], $outDir);
        }

        file_put_contents($outDir . '/oci-layout', json_encode(['imageLayoutVersion' => '1.0.0']));
        file_put_contents($outDir . '/index.json', json_encode([
            'schemaVersion' => 2,
            'mediaType' => 'application/vnd.oci.image.index.v1+json',
            'manifests' => [[
                'mediaType' => $ctype,
                'digest' => $digest,
                'size' => strlen($raw),
                'annotations' => [
                    'io.containerd.image.name' => $ref->canonicalName(),
                    'org.opencontainers.image.ref.name' => $ref->tag ?? $ref->digest,
                ],
            ]],
        ], JSON_THROW_ON_ERROR));

        return $digest;
    }

    /**
     * Packs a layout directory written by download() into a tar that
     * `docker load` (POST /images/load) accepts, streaming blob by blob.
     */
    public function buildLayoutTar(string $layoutDir, string $tarPath): void
    {
        $tar = new TarWriter($tarPath);
        $tar->addDirectory('blobs');
        $tar->addDirectory('blobs/sha256');
        $tar->addFile('oci-layout', $layoutDir . '/oci-layout');
        $tar->addFile('index.json', $layoutDir . '/index.json');
        foreach (scandir($layoutDir . '/blobs/sha256') ?: [] as $file) {
            if ($file === '.' || $file === '..' || str_ends_with($file, '.part')) {
                continue;
            }
            $tar->addFile('blobs/sha256/' . $file, $layoutDir . '/blobs/sha256/' . $file);
        }
        $tar->close();
    }

    /**
     * Every tag of the repository (follows the registry's paging). Used to
     * find newer VERSIONS - the digest check only sees the same tag moving.
     *
     * Registries with tens of thousands of tags (ghcr.io lists every build)
     * are cut off after $maxPages pages and reported as not complete.
     *
     * @return array{tags: string[], complete: bool}
     * @throws RegistryException
     */
    public function listTags(ImageReference $ref, int $maxPages = 15): array
    {
        $tags = [];
        $url = "https://{$ref->apiHost}/v2/{$ref->repository}/tags/list?n=1000";

        for ($page = 0; $page < $maxPages && $url !== null; $page++) {
            [$status, $headers, $body] = $this->authedRequest($ref, $url, ['Accept' => 'application/json']);
            if ($status !== 200) {
                throw new RegistryException("tag list for {$ref->canonicalName()} failed with HTTP {$status}", $status);
            }

            $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
            $tags = array_merge($tags, array_map('strval', $data['tags'] ?? []));

            $url = null;
            if (isset($headers['link']) && preg_match('/<([^>]+)>\s*;\s*rel="?next"?/i', $headers['link'], $m) === 1) {
                $url = str_starts_with($m[1], 'http') ? $m[1] : "https://{$ref->apiHost}{$m[1]}";
            }
        }

        return ['tags' => $tags, 'complete' => $url === null];
    }

    /**
     * A download test for the system check: loads ONE layer of a small standard image (the first of the
     * candidates that has a layer of a useful size), checks its SHA-256 and throws it away. Reads from the
     * registry only - nothing is imported into Docker. One attempt, no resuming: the point is to see
     * whether such a download works at all (Docker Desktop's "tls: bad record MAC" breaks exactly this).
     *
     * @param string[] $candidates image references such as "python:3-alpine"
     * @return array{bytes: int, seconds: float, image: string}
     * @throws RegistryException with the reason
     */
    public function probeBlob(array $candidates, string $platform, int $minBytes, int $maxBytes): array
    {
        $best = null; // [ref, digest, size] - the largest layer below the limit, if none is in the wanted range

        foreach ($candidates as $image) {
            $ref = ImageReference::parse($image);
            [$raw, $ctype] = $this->fetchManifest($ref, $ref->manifestReference());
            if (in_array($ctype, self::INDEX_TYPES, true)) {
                [$raw] = $this->fetchManifest($ref, $this->pickPlatform(json_decode($raw, true, flags: JSON_THROW_ON_ERROR), $platform)['digest']);
            }

            foreach (json_decode($raw, true, flags: JSON_THROW_ON_ERROR)['layers'] ?? [] as $layer) {
                $size = (int) ($layer['size'] ?? 0);
                if ($size >= $minBytes && $size <= $maxBytes) {
                    return $this->timedBlob($image, $ref, (string) $layer['digest'], $size);
                }
                if ($size <= $maxBytes && $size >= 1_000_000 && ($best === null || $size > $best[2])) {
                    $best = [$image, $ref, $size, (string) $layer['digest']];
                }
            }
        }

        if ($best !== null) {
            return $this->timedBlob($best[0], $best[1], $best[3], $best[2]);
        }

        throw new RegistryException('kein passendes Datenpaket zum Testen gefunden');
    }

    /**
     * @return array{bytes: int, seconds: float, image: string}
     */
    private function timedBlob(string $image, ImageReference $ref, string $digest, int $size): array
    {
        $path = tempnam(sys_get_temp_dir(), 'blob-probe-');
        $sink = fopen($path, 'wb');
        $started = microtime(true);
        try {
            [$status] = $this->authedRequest($ref, "https://{$ref->apiHost}/v2/{$ref->repository}/blobs/{$digest}", [], sink: $sink, blob: true);
            fclose($sink);
            $seconds = microtime(true) - $started;
            if ($status !== 200) {
                throw new RegistryException("das Datenpaket wurde mit HTTP {$status} abgelehnt");
            }
            clearstatcache(true, $path);
            if (filesize($path) !== $size) {
                throw new RegistryException('das Datenpaket kam unvollständig an (' . filesize($path) . ' von ' . $size . ' Bytes)');
            }
            if ('sha256:' . hash_file('sha256', $path) !== $digest) {
                throw new RegistryException('die Prüfsumme des Datenpakets stimmt nicht');
            }

            return ['bytes' => $size, 'seconds' => $seconds, 'image' => $image];
        } finally {
            if (is_resource($sink)) {
                fclose($sink);
            }
            @unlink($path);
        }
    }

    /**
     * @return array{0: string, 1: string} raw manifest bytes, media type
     */
    private function fetchManifest(ImageReference $ref, string $reference): array
    {
        $url = $this->manifestUrl($ref, $reference);
        [$status, $headers, $body] = $this->authedRequest($ref, $url, ['Accept' => implode(', ', self::ACCEPT)]);
        if ($status !== 200) {
            throw new RegistryException("manifest request for {$ref->canonicalName()} ({$reference}) failed with HTTP {$status}", $status);
        }

        return [$body, strtolower(trim(explode(';', $headers['content-type'] ?? '')[0]))];
    }

    private function manifestUrl(ImageReference $ref, string $reference): string
    {
        return "https://{$ref->apiHost}/v2/{$ref->repository}/manifests/{$reference}";
    }

    /**
     * @param array<string, mixed> $index
     * @return array<string, mixed>
     */
    private function pickPlatform(array $index, string $platform): array
    {
        [$os, $arch] = array_pad(explode('/', $platform), 2, '');
        foreach ($index['manifests'] ?? [] as $descriptor) {
            if (($descriptor['platform']['os'] ?? null) === $os && ($descriptor['platform']['architecture'] ?? null) === $arch) {
                return $descriptor;
            }
        }

        throw new RegistryException("no {$platform} variant in the image index");
    }

    private function blobPath(string $outDir, string $digest): string
    {
        return $outDir . '/blobs/sha256/' . explode(':', $digest, 2)[1];
    }

    private function verifyFile(string $path, string $digest): bool
    {
        return 'sha256:' . hash_file('sha256', $path) === $digest;
    }

    private function downloadBlob(ImageReference $ref, string $digest, int $size, string $outDir): void
    {
        $path = $this->blobPath($outDir, $digest);
        if (is_file($path) && filesize($path) === $size && $this->verifyFile($path, $digest)) {
            $this->say('  ' . substr($digest, 0, 19) . ' schon vorhanden');

            return;
        }

        $part = $path . '.part';
        $url = "https://{$ref->apiHost}/v2/{$ref->repository}/blobs/{$digest}";
        $attempt = 0;
        $stalled = 0;

        // Give up only after 10 attempts in a row without any progress: on the
        // machine this was written for, large transfers break every few
        // hundred MB, but resuming works.
        while ($stalled < 10) {
            $attempt++;
            clearstatcache(true, $part);
            $have = is_file($part) ? (int) filesize($part) : 0;
            if ($have > $size) {
                unlink($part);
                $have = 0;
            }
            if ($have === $size) {
                break;
            }

            $headers = $have > 0 ? ['Range' => "bytes={$have}-"] : [];
            $sink = fopen($part, $have > 0 ? 'ab' : 'wb');
            try {
                [$status] = $this->authedRequest($ref, $url, $headers, sink: $sink, blob: true);
                fclose($sink);
                if ($status !== 200 && $status !== 206) {
                    throw new RegistryException("blob request returned HTTP {$status}");
                }
            } catch (\Throwable $e) {
                if (is_resource($sink)) {
                    fclose($sink);
                }
                clearstatcache(true, $part);
                $now = is_file($part) ? (int) filesize($part) : 0;
                $stalled = $now > $have ? 0 : $stalled + 1;
                $this->say(sprintf('  %s Versuch %d: %s (%d/%d MB)', substr($digest, 0, 19), $attempt, $e->getMessage(), $now / 1e6, $size / 1e6));
                sleep(min(30, 3 * ($stalled + 1)));
                unset($this->tokens[$ref->apiHost . '|' . $ref->repository]);
                continue;
            }

            clearstatcache(true, $part);
            if (is_file($part) && filesize($part) === $size) {
                break;
            }
        }

        if (!is_file($part) || filesize($part) !== $size) {
            throw new RegistryException("blob {$digest} nach 10 Versuchen nicht vollständig");
        }
        if (!$this->verifyFile($part, $digest)) {
            unlink($part);
            throw new RegistryException("digest mismatch for {$digest}");
        }
        rename($part, $path);
        $this->say(sprintf('  %s ok (%d MB)', substr($digest, 0, 19), $size / 1e6));
    }

    /**
     * @param array<string, string> $headers
     * @param resource|null $sink
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function authedRequest(ImageReference $ref, string $url, array $headers, string $method = 'GET', $sink = null, bool $blob = false): array
    {
        $key = $ref->apiHost . '|' . $ref->repository;

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $h = $headers;
            if (isset($this->tokens[$key])) {
                $h['Authorization'] = 'Bearer ' . $this->tokens[$key];
            }

            $result = $this->followRequest($url, $h, $method, $sink, $blob);
            if ($result[0] === 401 && $attempt === 0) {
                $this->tokens[$key] = $this->fetchToken($ref, $result[1]['www-authenticate'] ?? '');
                continue;
            }

            return $result;
        }

        throw new RegistryException("authentication against {$ref->apiHost} failed");
    }

    private function fetchToken(ImageReference $ref, string $challenge): string
    {
        if (!preg_match_all('/(\w+)="([^"]*)"/', $challenge, $matches, PREG_SET_ORDER)) {
            throw new RegistryException("{$ref->apiHost} asked for authentication but sent no usable challenge");
        }
        $params = [];
        foreach ($matches as $m) {
            $params[strtolower($m[1])] = $m[2];
        }
        if (!isset($params['realm'])) {
            throw new RegistryException("{$ref->apiHost} sent a challenge without a token realm");
        }

        $url = $params['realm'] . '?' . http_build_query(array_filter([
            'service' => $params['service'] ?? null,
            'scope' => "repository:{$ref->repository}:pull",
        ]));
        [$status, , $body] = $this->request($url, [], 'GET', null, false);
        if ($status !== 200) {
            throw new RegistryException("token request for {$ref->repository} failed with HTTP {$status}");
        }

        $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $token = $data['token'] ?? $data['access_token'] ?? null;
        if (!is_string($token) || $token === '') {
            throw new RegistryException("token response for {$ref->repository} contained no token");
        }

        return $token;
    }

    /**
     * Follows redirects by hand so the registry's bearer token is never
     * forwarded to the (pre-signed) blob storage URL it redirects to.
     *
     * @param array<string, string> $headers
     * @param resource|null $sink
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function followRequest(string $url, array $headers, string $method, $sink, bool $blob): array
    {
        for ($hop = 0; $hop < 5; $hop++) {
            $result = $this->request($url, $headers, $method, $sink, $blob);
            if (!in_array($result[0], [301, 302, 303, 307, 308], true) || !isset($result[1]['location'])) {
                return $result;
            }

            unset($headers['Authorization']);
            $url = $result[1]['location'];
        }

        throw new RegistryException('too many redirects');
    }

    /**
     * @param array<string, string> $headers
     * @param resource|null $sink only written to on a 200/206 response
     * @return array{0: int, 1: array<string, string>, 2: string}
     */
    private function request(string $url, array $headers, string $method, $sink, bool $blob): array
    {
        $status = 0;
        $responseHeaders = [];
        $body = '';

        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        $ch = curl_init($url);
        $options = [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$status, &$responseHeaders): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $status = (int) (explode(' ', $line)[1] ?? 0);
                    $responseHeaders = [];
                } elseif (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($name))] = trim($value);
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($ch, string $data) use (&$status, &$body, $sink): int {
                if ($sink !== null && ($status === 200 || $status === 206)) {
                    $written = fwrite($sink, $data);

                    return $written === false ? 0 : $written;
                }
                $body .= $data;

                return strlen($data);
            },
        ];

        if ($method === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        }
        if ($blob) {
            // no overall limit for big blobs, but give up on a stalled connection
            $options[CURLOPT_TIMEOUT] = 0;
            $options[CURLOPT_LOW_SPEED_LIMIT] = 1024;
            $options[CURLOPT_LOW_SPEED_TIME] = 60;
        } else {
            $options[CURLOPT_TIMEOUT] = $this->timeoutSeconds;
        }

        curl_setopt_array($ch, $options);
        $ok = curl_exec($ch);
        if ($ok === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new RegistryException("request to {$url} failed: {$error}");
        }
        curl_close($ch);

        return [$status, $responseHeaders, $body];
    }

    private function say(string $message): void
    {
        if ($this->log !== null) {
            ($this->log)($message);
        }
    }
}
