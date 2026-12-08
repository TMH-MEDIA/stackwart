<?php

declare(strict_types=1);

namespace App\Logs;

use App\Docker\DockerClient;

/**
 * Finds the containers of THIS installation (dashboard and scheduler) without knowing their names: they are
 * the ones that run the same image and share the data volume of the container we are running in.
 */
final class ToolContainers
{
    public const DATA_DIR = '/data';

    /**
     * @return array<int, array{id: string, role: string}> dashboard first, then the scheduler
     */
    public static function find(DockerClient $docker, ?string $ownId = null): array
    {
        try {
            $own = $docker->inspectContainer($ownId ?? (string) gethostname());
        } catch (\Throwable) {
            return [];
        }

        return self::select($own, $docker->listContainers(true));
    }

    /**
     * @param array<string, mixed> $own the inspect result of our own container
     * @param array<int, array<string, mixed>> $containers the list of all containers
     * @return array<int, array{id: string, role: string}>
     */
    public static function select(array $own, array $containers): array
    {
        $dataKey = self::dataKey($own['Mounts'] ?? []);
        $imageId = (string) ($own['Image'] ?? '');
        $ownId = (string) ($own['Id'] ?? '');
        if ($dataKey === null) {
            return [];
        }

        $found = [];
        foreach ($containers as $c) {
            $sameImage = $imageId === '' || (string) ($c['ImageID'] ?? '') === $imageId;
            if (!$sameImage || self::dataKey($c['Mounts'] ?? []) !== $dataKey) {
                continue;
            }
            $id = (string) ($c['Id'] ?? '');
            // the dashboard starts "php-fpm/nginx", the scheduler is started with the argument "scheduler"
            $scheduler = preg_match('/\bscheduler\b/', (string) ($c['Command'] ?? '')) === 1;
            $found[] = ['id' => $id, 'role' => $scheduler ? 'Scheduler' : 'Dashboard', 'own' => $id === $ownId];
        }

        usort($found, static fn (array $a, array $b): int => [$a['role'] === 'Scheduler', $a['id']] <=> [$b['role'] === 'Scheduler', $b['id']]);

        // several of one role (an update in progress): number them
        $counts = array_count_values(array_column($found, 'role'));
        $seen = [];
        $result = [];
        foreach ($found as $f) {
            $seen[$f['role']] = ($seen[$f['role']] ?? 0) + 1;
            $result[] = ['id' => $f['id'], 'role' => $counts[$f['role']] > 1 ? $f['role'] . ' ' . $seen[$f['role']] : $f['role']];
        }

        return $result;
    }

    /**
     * What identifies the data volume: its name (volume) or its source folder (bind mount).
     *
     * @param array<int, array<string, mixed>> $mounts
     */
    private static function dataKey(array $mounts): ?string
    {
        foreach ($mounts as $m) {
            if (($m['Destination'] ?? '') === self::DATA_DIR) {
                $key = (string) (($m['Name'] ?? '') !== '' ? $m['Name'] : ($m['Source'] ?? ''));

                return $key === '' ? null : $key;
            }
        }

        return null;
    }
}
