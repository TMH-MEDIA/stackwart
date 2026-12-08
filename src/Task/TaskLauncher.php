<?php

declare(strict_types=1);

namespace App\Task;

/**
 * Starts a background task. A seam so the dashboard starts tasks the same way
 * everywhere - and tests can start none.
 */
interface TaskLauncher
{
    /**
     * @param array<string, mixed> $args what the task is to do, stored in the task file
     * @return array<string, mixed> the created task (see TaskStore)
     * @throws \App\Update\UpdateException if a task of this kind is still going
     */
    public function launch(string $kind, array $args = []): array;
}
