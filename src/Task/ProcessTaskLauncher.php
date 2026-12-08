<?php

declare(strict_types=1);

namespace App\Task;

/**
 * Creates the task file and starts bin/run-task.php as a detached process, so
 * the web request returns at once and the dashboard stays usable while the
 * work (minutes, for big Ollama models hours) goes on.
 */
final class ProcessTaskLauncher implements TaskLauncher
{
    public function __construct(
        private readonly TaskStore $store,
        private readonly string $configPath,
        private readonly string $projectDir,
    ) {
    }

    public function launch(string $kind, array $args = []): array
    {
        $task = $this->store->create($kind, [], $args);

        // PHP_BINARY is the php-fpm program when the dashboard runs under FPM, which is no command line
        $php = PHP_BINDIR . '/php';
        $command = sprintf(
            '%s %s %s %s %s > /dev/null 2>&1 &',
            escapeshellarg(is_executable($php) ? $php : PHP_BINARY),
            escapeshellarg($this->projectDir . '/bin/run-task.php'),
            escapeshellarg($this->configPath),
            escapeshellarg($kind),
            escapeshellarg($task['id']),
        );
        exec($command);

        return $task;
    }
}
