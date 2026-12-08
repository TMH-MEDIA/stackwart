<?php

declare(strict_types=1);

namespace App\SelfUpdate;

/**
 * The releases of Stackwart: the tags "vX.Y.Z" of its public repository on GitHub. Asks for the list
 * and downloads the package of one tag - over HTTPS only, nothing about this computer is sent.
 * STACKWART_TAGS_URL / STACKWART_ARCHIVE_URL point a test (or a mirror) somewhere else.
 */
final class ReleaseSource
{
    public const REPOSITORY = 'TMH-MEDIA/stackwart';
    private const TAGS_URL = 'https://api.github.com/repos/' . self::REPOSITORY . '/tags?per_page=100';
    private const ARCHIVE_URL = 'https://codeload.github.com/' . self::REPOSITORY . '/tar.gz/refs/tags/';
    private const MAX_PACKAGE_BYTES = 50 * 1024 * 1024;

    private readonly string $tagsUrl;
    private readonly string $archiveUrl;

    /**
     * @param (\Closure(string): string)|null $fetch url => body (throws on failure); null = curl
     */
    public function __construct(private readonly ?\Closure $fetch = null, ?string $tagsUrl = null, ?string $archiveUrl = null)
    {
        $this->tagsUrl = $tagsUrl ?? (getenv('STACKWART_TAGS_URL') ?: self::TAGS_URL);
        $this->archiveUrl = $archiveUrl ?? (getenv('STACKWART_ARCHIVE_URL') ?: self::ARCHIVE_URL);
    }

    /** The newest released version ("0.2.0"), or null when there is none yet. */
    public function latest(): ?string
    {
        $tags = json_decode($this->get($this->tagsUrl), true);
        if (!is_array($tags)) {
            throw new SelfUpdateException('Die Versionsliste war nicht lesbar.');
        }

        $latest = null;
        foreach ($tags as $tag) {
            if (preg_match('/^v(\d+\.\d+\.\d+)$/', (string) ($tag['name'] ?? ''), $m) !== 1) {
                continue; // previews and other tags are not releases
            }
            if ($latest === null || version_compare($m[1], $latest, '>')) {
                $latest = $m[1];
            }
        }

        return $latest;
    }

    public function download(string $version, string $targetFile): void
    {
        $body = $this->get($this->archiveUrl . 'v' . $version);
        if (!str_starts_with($body, "\x1f\x8b") || strlen($body) > self::MAX_PACKAGE_BYTES) {
            throw new SelfUpdateException('Das heruntergeladene Paket ist keine gültige Programmdatei.');
        }
        if (file_put_contents($targetFile, $body) !== strlen($body)) {
            throw new SelfUpdateException('Das Paket konnte nicht gespeichert werden (Speicherplatz?).');
        }
    }

    private function get(string $url): string
    {
        if ($this->fetch !== null) {
            return ($this->fetch)($url);
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => ['Accept: application/vnd.github+json', 'User-Agent: stackwart'],
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if (!is_string($body) || $status !== 200) {
            throw new SelfUpdateException('GitHub ist nicht erreichbar oder antwortet nicht wie erwartet (HTTP ' . $status . ').');
        }

        return $body;
    }
}
