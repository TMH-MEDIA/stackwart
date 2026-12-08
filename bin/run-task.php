<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Bootstrap\Services;
use App\Config\ConfigLoader;
use App\Ollama\OllamaClient;
use App\Task\OllamaPullTask;
use App\Task\OllamaStatusTask;
use App\Task\RefreshSummary;
use App\Task\SystemCheckTask;
use App\Task\TaskKind;
use App\Task\TaskReporter;
use App\Task\TaskRunner;

// Started in the background by the dashboard:
//   php bin/run-task.php <config.yaml> <kind> <taskId>
// The task was written to its task file beforehand; the outcome (and progress)
// goes back into the same file, which the dashboard polls.

$configPath = $argv[1] ?? null;
$kind = $argv[2] ?? null;
$taskId = $argv[3] ?? null;

if ($configPath === null || $kind === null || $taskId === null || !TaskKind::isValid($kind)) {
    fwrite(STDERR, 'usage: php bin/run-task.php <config.yaml> <refresh|ollama-status|ollama-pull|system-check> <taskId>' . PHP_EOL);
    exit(1);
}

$services = new Services(ConfigLoader::loadFromFile($configPath), configPath: $configPath);

(new TaskRunner($services->taskStore, [
    TaskKind::REFRESH => static fn (TaskReporter $reporter): string => RefreshSummary::of($services->statusService->refresh()),
    TaskKind::OLLAMA_STATUS => static fn (TaskReporter $reporter): string => OllamaStatusTask::run(
        $services->ollamaInventory,
        $services->ollamaStatus,
        $services->config->ollamaModels,
        $reporter,
    ),
    TaskKind::SYSTEM_CHECK => static fn (TaskReporter $reporter): string => SystemCheckTask::run(
        $services->systemCheck(),
        $services->statusRepository,
        $reporter,
    ),
    TaskKind::OLLAMA_PULL => static fn (TaskReporter $reporter): string => OllamaPullTask::run(
        new OllamaClient($services->config->ollamaHost),
        $services->ollamaInventory,
        $services->ollamaStatus,
        array_values(array_map('strval', (array) ($reporter->task()['args']['models'] ?? []))),
        $services->config->ollamaModels,
        $reporter,
    ),
]))->run($kind, $taskId);
