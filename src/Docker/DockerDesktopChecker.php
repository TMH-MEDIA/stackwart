<?php

declare(strict_types=1);

namespace App\Docker;

/**
 * Docker Desktop itself isn't a container, so none of the image checks can see
 * it. The installed version is readable from the engine ("Platform.Name" in
 * /version says "Docker Desktop 4.85.0 (235549)"), the newest one from the
 * same update feed Docker Desktop's own updater uses (a Sparkle appcast, one
 * per host OS and CPU).
 *
 * This only tells you that an update exists - installing it restarts Docker
 * and every container, which no tool running inside a container can (or
 * should) do for you.
 */
final class DockerDesktopChecker implements DockerDesktopStatusProvider
{
    public const RELEASE_NOTES_URL = 'https://docs.docker.com/desktop/release-notes/';

    public function __construct(
        private readonly DockerClient $docker,
        private readonly int $timeoutSeconds = 20,
    ) {
    }

    public function check(): DockerDesktopStatus
    {
        $version = $this->docker->version();
        $engine = (string) ($version['Version'] ?? '?');
        $platform = (string) ($version['Platform']['Name'] ?? '');

        $installed = self::parseInstalledVersion($platform);
        if ($installed === null) {
            return new DockerDesktopStatus(false, $engine, null, null, null, false, self::RELEASE_NOTES_URL, "Docker Engine {$engine} (kein Docker Desktop) - wird über den Paketmanager des Systems aktualisiert");
        }

        $feedUrl = self::feedUrlFor((string) ($version['KernelVersion'] ?? ''), (string) ($version['Arch'] ?? 'amd64'));
        if ($feedUrl === null) {
            return new DockerDesktopStatus(true, $engine, $installed, null, null, false, self::RELEASE_NOTES_URL, 'für dieses System gibt es keinen Update-Feed zum Vergleichen');
        }

        try {
            $latest = self::parseFeed($this->fetch($feedUrl));
        } catch (DockerClientException $e) {
            return new DockerDesktopStatus(true, $engine, $installed, null, null, false, self::RELEASE_NOTES_URL, $e->getMessage());
        }
        if ($latest === null) {
            return new DockerDesktopStatus(true, $engine, $installed, null, null, false, self::RELEASE_NOTES_URL, 'Update-Feed konnte nicht gelesen werden');
        }

        return new DockerDesktopStatus(
            true,
            $engine,
            $installed,
            $latest['version'],
            $latest['date'],
            version_compare($latest['version'], $installed, '>'),
            self::RELEASE_NOTES_URL,
            installerUrl: $latest['url'],
            installerBytes: $latest['bytes'],
        );
    }

    /**
     * "Docker Desktop 4.85.0 (235549)" -> "4.85.0"
     */
    public static function parseInstalledVersion(string $platformName): ?string
    {
        return preg_match('/^Docker Desktop (\d+\.\d+\.\d+)/', $platformName, $m) === 1 ? $m[1] : null;
    }

    /**
     * Which update feed belongs to this host. The engine runs inside Docker
     * Desktop's Linux VM, but the VM's kernel name gives the host away.
     */
    public static function feedUrlFor(string $kernelVersion, string $arch): ?string
    {
        $cpu = in_array($arch, ['arm64', 'aarch64'], true) ? 'arm64' : 'amd64';

        return match (true) {
            str_contains($kernelVersion, 'WSL2') || str_contains($kernelVersion, 'microsoft') => "https://desktop.docker.com/win/main/{$cpu}/appcast.xml",
            str_contains($kernelVersion, 'linuxkit') => "https://desktop.docker.com/mac/main/{$cpu}/appcast.xml",
            default => null,
        };
    }

    /**
     * The newest entry of a Sparkle appcast: "Version 4.94.0 (241994)".
     *
     * @return array{version: string, build: string, date: ?string, url: ?string, bytes: ?int}|null
     */
    public static function parseFeed(string $xml): ?array
    {
        if (!preg_match('#<item>(.*?)</item>#s', $xml, $item)) {
            return null;
        }
        if (!preg_match('#<title>\s*Version (\d+\.\d+\.\d+)(?: \((\d+)\))?#', $item[1], $title)) {
            return null;
        }

        $date = null;
        if (preg_match('#<pubDate>([^<]+)</pubDate>#', $item[1], $pub)) {
            $parsed = date_create(trim($pub[1]));
            $date = $parsed !== false ? $parsed->format('Y-m-d') : null;
        }

        // the first enclosure is the full installer; the delta updaters sit inside <sparkle:deltas>
        $full = preg_replace('#<sparkle:deltas>.*?</sparkle:deltas>#s', '', $item[1]) ?? $item[1];
        $url = null;
        $bytes = null;
        if (preg_match('#<enclosure\s[^>]*>#', $full, $enclosure)) {
            if (preg_match('#\surl="([^"]+)"#', $enclosure[0], $u) && preg_match('#^https://desktop\.docker\.com/#', $u[1])) {
                $url = str_replace(' ', '%20', $u[1]);
            }
            if (preg_match('#\slength="(\d+)"#', $enclosure[0], $l)) {
                $bytes = (int) $l[1];
            }
        }

        return ['version' => $title[1], 'build' => $title[2] ?? '', 'date' => $date, 'url' => $url, 'bytes' => $bytes];
    }

    private function fetch(string $url): string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = $body === false ? curl_error($ch) : '';
        curl_close($ch);

        if ($body === false || $status !== 200) {
            throw new DockerClientException("Docker Desktop update feed {$url} not available (" . ($error !== '' ? $error : "HTTP {$status}") . ')');
        }

        return $body;
    }
}
