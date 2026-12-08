<?php

declare(strict_types=1);

namespace App\Docker;

/**
 * The stored Docker Desktop result is as old as the last check (once a day, or
 * the button). Installing Docker Desktop is exactly the thing that happens in
 * between: the page would go on offering the update that was just installed.
 * Asking the engine which version it is costs nothing, so the page does that -
 * and only if the answer differs from the stored one, checks anew.
 */
final class DesktopRecheck
{
    /**
     * @param \Closure(): string $platformName the engine's "Platform.Name", e.g. "Docker Desktop 4.98.0 (1234)"
     * @return DockerDesktopStatus|null the new result, or null if the stored one still fits (or nothing can be said)
     */
    public static function ifReinstalled(DockerDesktopStatus $stored, \Closure $platformName, DockerDesktopStatusProvider $checker): ?DockerDesktopStatus
    {
        if (!$stored->isDesktop) {
            return null;
        }

        try {
            $installed = DockerDesktopChecker::parseInstalledVersion($platformName());
            if ($installed === null || $installed === $stored->installedVersion) {
                return null;
            }

            return $checker->check();
        } catch (\Throwable) {
            return null; // Docker is just restarting, or not answering: keep what we have
        }
    }
}
