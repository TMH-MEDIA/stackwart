<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Bootstrap\Services;
use App\Config\ConfigLoader;
use App\Notify\NotificationService;
use App\Update\UpdateJobRunner;
use App\Update\UpdateJobSummary;

// Started in the background by the dashboard or the scheduler:
//   php bin/run-update-job.php <config.yaml> <jobId>
// The job (which containers) was written to the job file beforehand;
// progress goes back into the same file, which the dashboard polls.
// When the run is over, one notification with the result goes out.

$configPath = $argv[1] ?? null;
$jobId = $argv[2] ?? null;

if ($configPath === null || $jobId === null) {
    fwrite(STDERR, 'usage: php bin/run-update-job.php <config.yaml> <jobId>' . PHP_EOL);
    exit(1);
}

$services = new Services(ConfigLoader::loadFromFile($configPath), configPath: $configPath);

$onFinished = static function (array $job) use ($services): void {
    $summary = UpdateJobSummary::of($job);
    (new NotificationService($services->settings->notifyChannels()))->send($summary['title'], $summary['message']);
};

(new UpdateJobRunner(
    $services->updateChecker,
    $services->restartExecutor,
    $services->jobStore,
    $services->statusService,
    $services->timings,
    $onFinished,
    $services->composePlans,
    $services->composeApplier,
))->run($jobId);
