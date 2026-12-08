<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Backup\BackupException;
use App\Backup\BackupService;
use App\Config\ConfigLoader;
use App\Config\Paths;
use App\Docker\DockerClient;
use App\Storage\Database;

$configPath = $argv[1] ?? Paths::configFile();
$containerName = $argv[2] ?? null;

if ($containerName === null) {
    fwrite(STDERR, "usage: php bin/backup.php <config.yaml> <container-name>" . PHP_EOL);
    exit(1);
}

$config = ConfigLoader::loadFromFile($configPath);

if (!$config->backupEnabled) {
    fwrite(STDERR, "backup.enabled is false in {$configPath}, nothing to do" . PHP_EOL);
    exit(1);
}

$docker = new DockerClient();
$db = new Database('/data/updates.db');
$backup = new BackupService($docker, $db, $config->backupPath, $config->backupVolumeName, $config->backupRetentionDays);

try {
    $result = $backup->backupContainer($containerName);

    echo "Backup OK: {$result->containerName} -> {$result->backupDir}" . PHP_EOL;
    echo "  config: {$result->configPath}" . PHP_EOL;
    foreach ($result->snapshots as $snapshot) {
        if ($snapshot->skipped) {
            echo "  skipped {$snapshot->destination} (type={$snapshot->type}, not backed up)" . PHP_EOL;
            continue;
        }
        $sizeKb = number_format($snapshot->sizeBytes / 1024, 1);
        echo "  {$snapshot->destination} ({$snapshot->type}:{$snapshot->source}) -> {$snapshot->archivePath} ({$sizeKb} KB)" . PHP_EOL;
    }

    $deleted = $backup->cleanupOldBackups();
    if ($deleted > 0) {
        echo "Cleaned up {$deleted} backup(s) older than {$config->backupRetentionDays} days" . PHP_EOL;
    }
} catch (BackupException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
