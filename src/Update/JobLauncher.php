<?php

declare(strict_types=1);

namespace App\Update;

/**
 * Starts an update run in the background. A seam so the dashboard and the
 * scheduler start runs the same way - and tests can start none.
 */
interface JobLauncher
{
    /**
     * @param string[] $names containers to update, one after the other
     * @return array<string, mixed> the created job (see UpdateJobStore)
     * @throws UpdateException if another run is still going
     */
    public function launch(array $names): array;
}
