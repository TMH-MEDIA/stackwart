<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\ConfigLoader;
use App\Config\Paths;
use App\Docker\DockerClient;
use App\Restore\ContainerConfigTranslator;
use App\Restore\RestoreException;
use App\Restore\RestoreService;
use App\Storage\Database;

$configPath = $argv[1] ?? Paths::configFile();
$containerName = $argv[2] ?? null;
$backupId = isset($argv[3]) ? (int) $argv[3] : null;

if ($containerName === null) {
    fwrite(STDERR, 'usage: php bin/restore.php <config.yaml> <container-name> [backup-id]' . PHP_EOL);
    exit(1);
}

$config = ConfigLoader::loadFromFile($configPath);
$docker = new DockerClient();
$db = new Database('/data/updates.db');
$restore = new RestoreService($docker, $db, new ContainerConfigTranslator(), $config->backupPath, $config->backupVolumeName);

try {
    $result = $restore->restoreContainer($containerName, $backupId);

    echo "Restore OK: {$result->containerName} (from backup {$result->backupDir}), container {$result->containerId}" . PHP_EOL;
} catch (RestoreException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
