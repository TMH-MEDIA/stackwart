<?php

declare(strict_types=1);

namespace App\Docker;

/**
 * Short-lived containers that are not services: the helpers this tool starts
 * for backups and restores (Docker gives them random names like
 * "nervous_noyce") and one-off runs of Compose (`docker compose run`). They
 * must not show up in the checks, the plan or the container list.
 */
final class HelperContainers
{
    public const LABEL = 'stackwart.helper';

    /** The label under the tool's earlier name; such a helper may still be around. */
    public const EARLIER_LABEL = 'update-tool.helper';

    /**
     * The labels a helper container is created with.
     *
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [self::LABEL => '1'];
    }

    /**
     * @param array<string, mixed> $labels the labels of a container (from the container list)
     */
    public static function isNotAService(array $labels): bool
    {
        if (($labels[self::LABEL] ?? '') === '1' || ($labels[self::EARLIER_LABEL] ?? '') === '1') {
            return true;
        }

        return strtolower((string) ($labels['com.docker.compose.oneoff'] ?? '')) === 'true';
    }
}
