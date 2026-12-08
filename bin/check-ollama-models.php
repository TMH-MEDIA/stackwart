<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Bootstrap\Services;
use App\Config\ConfigLoader;
use App\Config\Paths;
use App\Ollama\OllamaClientException;

$configPath = $argv[1] ?? Paths::configFile();

// effective config: config.yaml plus anything changed in the dashboard
$services = new Services(ConfigLoader::loadFromFile($configPath));
$config = $services->config;

if (!$config->ollamaEnabled) {
    echo 'ollama_models.enabled is false, nothing to check.' . PHP_EOL;
    exit(0);
}

foreach ($config->ollamaModels as $model) {
    try {
        $result = $services->ollamaChecker->check($model);
    } catch (OllamaClientException $e) {
        fwrite(STDERR, "{$model}: {$e->getMessage()}" . PHP_EOL);
        continue;
    }

    if ($result->skippedMissing) {
        echo "{$model}: auf der Instanz nicht vorhanden, übersprungen (ollama_models.pull_missing ist aus)" . PHP_EOL;
        continue;
    }

    if (!$result->updateAvailable) {
        echo "{$model}: up to date ({$result->newDigest})" . PHP_EOL;
        continue;
    }

    $oldLabel = $result->oldDigest ?? '(not present locally before)';
    echo "{$model}: UPDATED {$oldLabel} -> {$result->newDigest}" . PHP_EOL;
}
