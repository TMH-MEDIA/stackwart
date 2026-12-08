<?php

declare(strict_types=1);

namespace App\Update;

/**
 * Creates the job file and starts bin/run-update-job.php as a detached
 * process. Doing the work inside the caller would freeze the single-threaded
 * dashboard (and the scheduler's other duties) for the minutes it takes.
 */
final class ProcessJobLauncher implements JobLauncher
{
    public function __construct(
        private readonly UpdateJobStore $store,
        private readonly string $configPath,
        private readonly string $projectDir,
    ) {
    }

    public function launch(array $names): array
    {
        $job = $this->store->create(array_map('strval', $names));

        // PHP_BINARY is the php-fpm program when the dashboard runs under FPM, which is no command line
        $php = PHP_BINDIR . '/php';
        $command = sprintf(
            '%s %s %s %s > /dev/null 2>&1 &',
            escapeshellarg(is_executable($php) ? $php : PHP_BINARY),
            escapeshellarg($this->projectDir . '/bin/run-update-job.php'),
            escapeshellarg($this->configPath),
            escapeshellarg($job['id']),
        );
        exec($command);

        return $job;
    }
}
