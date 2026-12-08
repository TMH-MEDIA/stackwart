<?php

declare(strict_types=1);

namespace App\Dashboard;

/**
 * Tells where a file the tool reads (config.yaml, secrets.env) lies on the
 * computer running Docker, by looking at the mounts of the tool's own container.
 */
final class ConfigLocation
{
    /**
     * @param array<int, array<string, mixed>> $mounts the "Mounts" of `docker inspect` for this container
     * @return string|null a sentence about the folder on the host, null if the file is not on a mount
     */
    public static function hostHint(array $mounts, string $file, bool $toBeEdited = true): ?string
    {
        $best = null;
        foreach ($mounts as $mount) {
            $destination = rtrim((string) ($mount['Destination'] ?? ''), '/');
            if ($destination === '' || !str_starts_with($file, $destination . '/')) {
                continue;
            }
            if ($best === null || strlen($destination) > strlen(rtrim((string) $best['Destination'], '/'))) {
                $best = $mount;
            }
        }
        if ($best === null) {
            return null;
        }

        if (($best['Type'] ?? '') === 'volume') {
            return 'liegt im Docker-Volume "' . ($best['Name'] ?? '?') . '"' . ($toBeEdited ? ' (kein sichtbarer Ordner - zum Bearbeiten besser einen Ordner einbinden, siehe README)' : '');
        }

        return 'liegt auf dem Rechner im Ordner ' . ($best['Source'] ?? '?') . ' (so sieht Docker den Pfad)';
    }
}
