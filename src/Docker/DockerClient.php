<?php

declare(strict_types=1);

namespace App\Docker;

final class DockerClient
{
    private readonly string $transport;
    private readonly string $unixSocketPath;
    private readonly string $tcpBaseUrl;

    public function __construct(
        string $dsn = 'unix:///var/run/docker.sock',
        private readonly string $apiVersion = 'v1.41',
        private readonly int $timeoutSeconds = 30,
    ) {
        if (str_starts_with($dsn, 'unix://')) {
            $this->transport = 'unix';
            $this->unixSocketPath = substr($dsn, strlen('unix://'));
            $this->tcpBaseUrl = '';
        } elseif (str_starts_with($dsn, 'tcp://') || str_starts_with($dsn, 'http://')) {
            $this->transport = 'tcp';
            $this->unixSocketPath = '';
            $this->tcpBaseUrl = str_replace('tcp://', 'http://', $dsn);
        } else {
            throw new DockerClientException("unsupported Docker connection DSN \"{$dsn}\", expected unix:// or tcp://");
        }
    }

    public function ping(): bool
    {
        [$status] = $this->rawRequest('GET', '/_ping');

        return $status === 200;
    }

    /**
     * @return array<string, mixed>
     */
    public function version(): array
    {
        return $this->request('GET', '/version');
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    public function listContainers(bool $all = true, array $filters = []): array
    {
        $query = ['all' => $all ? '1' : '0'];
        if ($filters !== []) {
            $query['filters'] = json_encode($filters, JSON_THROW_ON_ERROR);
        }

        return $this->request('GET', '/containers/json', $query);
    }

    /**
     * @return array<string, mixed>
     */
    public function inspectContainer(string $idOrName): array
    {
        return $this->request('GET', '/containers/' . rawurlencode($idOrName) . '/json');
    }

    /**
     * One resource sample (CPU, memory, ...). Docker takes about a second to
     * fill in the "previous" CPU reading the load is calculated from.
     *
     * @return array<string, mixed>
     */
    public function containerStats(string $idOrName): array
    {
        return $this->request('GET', '/containers/' . rawurlencode($idOrName) . '/stats', ['stream' => 'false']);
    }

    /**
     * @return array<string, mixed>
     */
    public function inspectImage(string $idOrName): array
    {
        return $this->request('GET', '/images/' . rawurlencode($idOrName) . '/json');
    }

    /**
     * Pulls an image if it isn't already present locally. Blocking, drains the
     * whole pull progress stream (fine for small helper images like alpine).
     */
    public function ensureImage(string $image): void
    {
        try {
            $this->inspectImage($image);
            return;
        } catch (DockerClientException) {
            // not present locally, fall through to pull
        }

        $this->pullImage($image);
    }

    /**
     * Always pulls, even if the image is already present locally - used to
     * check for/apply updates. Blocking, drains the whole progress stream.
     */
    public function pullImage(string $image): void
    {
        if (str_contains($image, '@')) {
            // digest-pinned reference, e.g. "python@sha256:..." - the digest
            // is embedded in fromImage itself, no separate tag param.
            $query = ['fromImage' => $image];
        } else {
            [$repo, $tag] = str_contains($image, ':') ? explode(':', $image, 2) : [$image, 'latest'];
            $query = ['fromImage' => $repo, 'tag' => $tag];
        }

        [$status, $body] = $this->rawRequest(
            'POST',
            '/' . $this->apiVersion . '/images/create',
            $query,
            timeoutOverride: 1800,
        );

        if ($status >= 400) {
            throw new DockerClientException("failed to pull image \"{$image}\" ({$status}): {$body}");
        }

        $this->assertNoStreamError($body, "failed to pull image \"{$image}\"");
    }

    /**
     * Imports an image tar (docker save format or OCI layout) via
     * POST /images/load, streaming the file instead of reading it into memory.
     */
    public function loadImage(string $tarPath): void
    {
        $size = filesize($tarPath);
        $in = fopen($tarPath, 'rb');
        if ($size === false || $in === false) {
            throw new DockerClientException("cannot read image tar {$tarPath}");
        }

        $options = [
            CURLOPT_URL => $this->endpointUrl('/' . $this->apiVersion . '/images/load', ['quiet' => '1']),
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_UPLOAD => true,
            CURLOPT_INFILE => $in,
            CURLOPT_INFILESIZE => $size,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 3600,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-tar', 'Expect:'],
        ];
        if ($this->transport === 'unix') {
            $options[CURLOPT_UNIX_SOCKET_PATH] = $this->unixSocketPath;
        }

        $ch = curl_init();
        curl_setopt_array($ch, $options);
        $body = curl_exec($ch);
        $error = $body === false ? curl_error($ch) : '';
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        fclose($in);

        if ($body === false) {
            throw new DockerClientException("image load request failed: {$error}");
        }
        if ($status >= 400) {
            throw new DockerClientException("image load failed ({$status}): {$body}");
        }

        $this->assertNoStreamError($body, 'image load failed');
    }

    /**
     * Snapshots a container into a new local image tagged $repo:$tag (which
     * carries no registry digest, unlike a pulled image). Returns the image ID.
     */
    public function commitContainer(string $container, string $repo, string $tag, string $comment = ''): string
    {
        $result = $this->request('POST', '/commit', ['container' => $container, 'repo' => $repo, 'tag' => $tag, 'comment' => $comment]);

        return $result['Id'];
    }

    public function removeImage(string $nameOrId, bool $force = false): void
    {
        [$status, $body] = $this->rawRequest(
            'DELETE',
            '/' . $this->apiVersion . '/images/' . rawurlencode($nameOrId),
            ['force' => $force ? '1' : '0'],
        );

        if ($status >= 400 && $status !== 404) {
            throw new DockerClientException("failed to remove image \"{$nameOrId}\" ({$status}): {$body}");
        }
    }

    /**
     * Docker reports failures that happen mid-stream (e.g. "tls: bad record
     * MAC" halfway through a layer) as an {"error": ...} line inside an HTTP
     * 200 response, so the status code alone can't be trusted for pulls/loads.
     */
    private function assertNoStreamError(string $body, string $context): void
    {
        foreach (preg_split('/\r?\n/', trim($body)) ?: [] as $line) {
            if ($line === '') {
                continue;
            }
            $decoded = json_decode($line, true);
            if (is_array($decoded) && isset($decoded['error'])) {
                throw new DockerClientException("{$context}: {$decoded['error']}");
            }
        }
    }

    /**
     * @param array<string, mixed> $query
     */
    private function endpointUrl(string $path, array $query = []): string
    {
        $url = ($this->transport === 'unix' ? 'http://localhost' : $this->tcpBaseUrl) . $path;

        return $query === [] ? $url : $url . '?' . http_build_query($query);
    }

    public function tagImage(string $sourceImage, string $targetRepo, string $targetTag): void
    {
        [$status, $body] = $this->rawRequest(
            'POST',
            '/' . $this->apiVersion . '/images/' . rawurlencode($sourceImage) . '/tag',
            ['repo' => $targetRepo, 'tag' => $targetTag],
        );

        if ($status >= 400) {
            throw new DockerClientException("failed to tag image \"{$sourceImage}\" as \"{$targetRepo}:{$targetTag}\" ({$status}): {$body}");
        }
    }

    public function createVolume(string $name): void
    {
        try {
            $this->request('GET', '/volumes/' . rawurlencode($name));
            return;
        } catch (DockerClientException) {
            // not present, create it
        }

        $this->request('POST', '/volumes/create', body: ['Name' => $name]);
    }

    public function removeVolume(string $name, bool $force = true): void
    {
        [$status, $body] = $this->rawRequest(
            'DELETE',
            '/' . $this->apiVersion . '/volumes/' . rawurlencode($name),
            ['force' => $force ? '1' : '0'],
        );

        if ($status >= 400 && $status !== 404) {
            throw new DockerClientException("failed to remove volume \"{$name}\" ({$status}): {$body}");
        }
    }

    /**
     * @param array<string, mixed> $config Docker container-create payload (Image, Cmd, HostConfig, ...)
     */
    public function createContainer(array $config, ?string $name = null): string
    {
        $query = $name !== null ? ['name' => $name] : [];
        $result = $this->request('POST', '/containers/create', $query, $config);

        return $result['Id'];
    }

    public function startContainer(string $id): void
    {
        [$status, $body] = $this->rawRequest('POST', '/' . $this->apiVersion . '/containers/' . rawurlencode($id) . '/start');

        if ($status >= 400 && $status !== 304) {
            throw new DockerClientException("failed to start container \"{$id}\" ({$status}): {$body}");
        }
    }

    /**
     * Blocks until the container exits. Returns its exit code.
     */
    public function waitContainer(string $id, int $timeoutSeconds = 120): int
    {
        $result = $this->request(
            'POST',
            '/containers/' . rawurlencode($id) . '/wait',
            ['condition' => 'not-running'],
            timeoutOverride: $timeoutSeconds,
        );

        return (int) $result['StatusCode'];
    }

    public function containerLogs(string $id): string
    {
        [$status, $body] = $this->rawRequest(
            'GET',
            '/' . $this->apiVersion . '/containers/' . rawurlencode($id) . '/logs',
            ['stdout' => '1', 'stderr' => '1'],
        );

        if ($status >= 400) {
            throw new DockerClientException("failed to fetch logs for container \"{$id}\" ({$status}): {$body}");
        }

        return $body;
    }

    /**
     * The last lines of a container's log (stdout and stderr), with the time of each line. The raw
     * answer: for containers without a terminal it is Docker's multiplexed stream (see LogsLogParser).
     */
    public function containerLogsTail(string $id, int $lines, bool $timestamps = true): string
    {
        [$status, $body] = $this->rawRequest(
            'GET',
            '/' . $this->apiVersion . '/containers/' . rawurlencode($id) . '/logs',
            ['stdout' => '1', 'stderr' => '1', 'tail' => (string) max(1, $lines), 'timestamps' => $timestamps ? '1' : '0'],
            timeoutOverride: 15,
        );

        if ($status >= 400) {
            throw new DockerClientException("failed to fetch logs for container ({$status})");
        }

        return $body;
    }

    /**
     * A file or folder of a container (also a stopped one, also inside its bind mounts) as a tar archive -
     * what `docker cp` reads.
     */
    public function containerArchive(string $id, string $path): string
    {
        [$status, $body] = $this->rawRequest(
            'GET',
            '/' . $this->apiVersion . '/containers/' . rawurlencode($id) . '/archive',
            ['path' => $path],
        );

        if ($status >= 400) {
            throw new DockerClientException("failed to read {$path} of container \"{$id}\" ({$status}): {$body}");
        }

        return $body;
    }

    /**
     * Unpacks a tar archive into a folder of a container (also a stopped one; into a bind mount it
     * writes to the host folder) - what `docker cp` writes.
     */
    public function putContainerArchive(string $id, string $path, string $tar): void
    {
        [$status, $body] = $this->rawRequest(
            'PUT',
            '/' . $this->apiVersion . '/containers/' . rawurlencode($id) . '/archive',
            ['path' => $path],
            rawBody: $tar,
            contentType: 'application/x-tar',
        );

        if ($status >= 400) {
            throw new DockerClientException("failed to write into {$path} of container \"{$id}\" ({$status}): {$body}");
        }
    }

    public function removeContainer(string $id, bool $force = true, bool $removeVolumes = false): void
    {
        [$status, $body] = $this->rawRequest(
            'DELETE',
            '/' . $this->apiVersion . '/containers/' . rawurlencode($id),
            ['force' => $force ? '1' : '0', 'v' => $removeVolumes ? '1' : '0'],
        );

        if ($status >= 400 && $status !== 404) {
            throw new DockerClientException("failed to remove container \"{$id}\" ({$status}): {$body}");
        }
    }

    public function stopContainer(string $id, int $timeoutSeconds = 10): void
    {
        [$status, $body] = $this->rawRequest(
            'POST',
            '/' . $this->apiVersion . '/containers/' . rawurlencode($id) . '/stop',
            ['t' => (string) $timeoutSeconds],
            timeoutOverride: $timeoutSeconds + 10,
        );

        if ($status >= 400 && $status !== 304 && $status !== 404) {
            throw new DockerClientException("failed to stop container \"{$id}\" ({$status}): {$body}");
        }
    }

    /**
     * @param array<string, mixed> $endpointConfig e.g. ['Aliases' => [...], 'IPAMConfig' => [...]]
     */
    public function connectNetwork(string $networkName, string $containerId, array $endpointConfig = []): void
    {
        $this->request('POST', '/networks/' . rawurlencode($networkName) . '/connect', body: [
            'Container' => $containerId,
            'EndpointConfig' => $endpointConfig,
        ]);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     */
    private function request(string $method, string $path, array $query = [], ?array $body = null, ?int $timeoutOverride = null): mixed
    {
        [$status, $responseBody] = $this->rawRequest($method, '/' . $this->apiVersion . $path, $query, $body, $timeoutOverride);

        $decoded = $responseBody === '' ? null : json_decode($responseBody, true, flags: JSON_THROW_ON_ERROR);

        if ($status >= 400) {
            $message = is_array($decoded) && isset($decoded['message']) ? $decoded['message'] : $responseBody;
            throw new DockerClientException("Docker API error ({$status}) for {$method} {$path}: {$message}");
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     * @return array{0: int, 1: string}
     */
    private function rawRequest(string $method, string $path, array $query = [], ?array $body = null, ?int $timeoutOverride = null, ?string $rawBody = null, ?string $contentType = null): array
    {
        $url = ($this->transport === 'unix' ? 'http://localhost' : $this->tcpBaseUrl) . $path;
        if ($query !== []) {
            $url .= '?' . http_build_query($query);
        }

        $headers = ['Accept: application/json'];

        $ch = curl_init();
        $options = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeoutOverride ?? $this->timeoutSeconds,
        ];

        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR);
            $headers[] = 'Content-Type: application/json';
        } elseif ($rawBody !== null) {
            $options[CURLOPT_POSTFIELDS] = $rawBody;
            $headers[] = 'Content-Type: ' . ($contentType ?? 'application/octet-stream');
        }

        $options[CURLOPT_HTTPHEADER] = $headers;

        if ($this->transport === 'unix') {
            $options[CURLOPT_UNIX_SOCKET_PATH] = $this->unixSocketPath;
        }

        curl_setopt_array($ch, $options);
        $responseBody = curl_exec($ch);

        if ($responseBody === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new DockerClientException("Docker API request failed: {$error}");
        }

        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        return [$status, $responseBody];
    }
}
