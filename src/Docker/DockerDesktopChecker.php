<?php

declare(strict_types=1);

namespace App\Docker;

/**
 * Docker Desktop itself isn't a container, so none of the image checks can see
 * it. The installed version is readable from the engine ("Platform.Name" in
 * /version says "Docker Desktop 4.85.0 (235549)"), the newest one from the
 * same update feed Docker Desktop's own updater uses (appcast.json, one per
 * host OS and CPU). The older appcast.xml next to it is no longer kept up to date.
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
            str_contains($kernelVersion, 'WSL2') || str_contains($kernelVersion, 'microsoft') => "https://desktop.docker.com/win/main/{$cpu}/appcast.json",
            str_contains($kernelVersion, 'linuxkit') => "https://desktop.docker.com/mac/main/{$cpu}/appcast.json",
            default => null,
        };
    }

    /**
     * The newest release in Docker Desktop's feed. The list is not ordered newest first, and
     * "Visibility" is the share of installations a release is already offered to.
     *
     * @return array{version: string, build: string, date: ?string, url: ?string, bytes: ?int}|null
     */
    public static function parseFeed(string $json): ?array
    {
        $feed = json_decode($json, true);
        $newest = null;
        foreach (is_array($feed) && is_array($feed['Items'] ?? null) ? $feed['Items'] : [] as $item) {
            $version = (string) ($item['AppVersion'] ?? '');
            if (preg_match('/^\d+\.\d+\.\d+$/', $version) !== 1 || (string) ($item['Visibility'] ?? '100') === '0') {
                continue;
            }
            if ($newest === null || version_compare($version, (string) $newest['AppVersion'], '>')) {
                $newest = $item;
            }
        }
        if ($newest === null) {
            return null;
        }

        $url = null;
        $bytes = null;
        foreach ((array) ($newest['Artifacts'] ?? []) as $artifact) {
            // the installer people double-click; the feed also lists .msi/.pkg for administrators
            if (!in_array($artifact['Type'] ?? '', ['exe', 'dmg'], true)) {
                continue;
            }
            if (preg_match('#^https://desktop\.docker\.com/#', (string) ($artifact['URL'] ?? '')) === 1) {
                $url = str_replace(' ', '%20', (string) $artifact['URL']);
                $bytes = ctype_digit((string) ($artifact['Length'] ?? '')) ? (int) $artifact['Length'] : null;
            }
            break;
        }

        $parsed = isset($newest['Date']) ? date_create((string) $newest['Date']) : false;

        return [
            'version' => (string) $newest['AppVersion'],
            'build' => (string) ($newest['BuildNumber'] ?? ''),
            'date' => $parsed !== false ? $parsed->format('Y-m-d') : null,
            'url' => $url,
            'bytes' => $bytes,
        ];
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
