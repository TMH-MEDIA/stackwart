<?php

declare(strict_types=1);

namespace App\Task;

use App\Status\RefreshResult;

/**
 * The one-line result text of "Jetzt auf Updates pruefen".
 */
final class RefreshSummary
{
    public static function of(RefreshResult $result): string
    {
        $parts = [];

        $containers = $result->updatesAvailable();
        $parts[] = $containers === 0 ? 'bei den Containern ist nichts zu aktualisieren' : "{$containers} Container-Update(s) verfügbar";

        $desktop = $result->dockerDesktop;
        if ($desktop !== null && $desktop->updateAvailable) {
            $parts[] = "Docker Desktop {$desktop->installedVersion} -> {$desktop->latestVersion} verfügbar";
        }

        return 'Geprüft: ' . implode(', ', $parts) . '.';
    }
}
