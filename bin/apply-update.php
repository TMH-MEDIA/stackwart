<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Bootstrap\Services;
use App\Config\ConfigLoader;
use App\Config\Paths;
use App\Config\ContainerPolicy;
use App\Update\UpdateException;

$args = array_values(array_filter(array_slice($argv, 1), static fn (string $a) => !str_starts_with($a, '--')));
$allowCompose = in_array('--allow-compose-managed', $argv, true);

$configPath = $args[0] ?? Paths::configFile();
$containerName = $args[1] ?? null;

if ($containerName === null) {
    fwrite(STDERR, 'usage: php bin/apply-update.php <config.yaml> <container-name> [--allow-compose-managed]' . PHP_EOL);
    fwrite(STDERR, 'Explicit, one-container-at-a-time recreate - only actually touches the' . PHP_EOL);
    fwrite(STDERR, 'container if its policy is "restart" and an update is available.' . PHP_EOL);
    fwrite(STDERR, 'bin/check-updates.php never does this on its own.' . PHP_EOL);
    exit(1);
}

$services = new Services(ConfigLoader::loadFromFile($configPath), log: static fn (string $m) => fwrite(STDERR, "  [log] {$m}" . PHP_EOL));
$policy = $services->config->policyFor($containerName); // config.yaml + dashboard overrides

if ($policy !== ContainerPolicy::Restart) {
    fwrite(STDERR, "\"{$containerName}\" has policy \"{$policy->value}\", not \"restart\" - nothing to apply here." . PHP_EOL);
    exit(1);
}

$check = $services->updateChecker->check($containerName);

if ($check->isSelf) {
    fwrite(STDERR, "\"{$containerName}\" is the container this process runs in - it cannot replace itself." . PHP_EOL);
    exit(1);
}

if ($check->composeProject !== null && !$allowCompose) {
    fwrite(STDERR, "\"{$containerName}\" is managed by Compose project \"{$check->composeProject}\". Recreating it here would be undone" . PHP_EOL);
    fwrite(STDERR, 'by the next `compose up`; update it through that setup, or pass --allow-compose-managed if you know what you are doing.' . PHP_EOL);
    exit(1);
}

if (!$check->updateAvailable) {
    echo "{$containerName} [{$check->image}]: kein Update ({$check->status->value}" . ($check->detail ? ", {$check->detail}" : '') . ').' . PHP_EOL;
    exit(0);
}

echo "Update verfügbar für {$containerName} [{$check->image}] (Registry-Digest {$check->remoteDigest})." . PHP_EOL;
echo 'Backup, Image laden, Container ersetzen, prüfen ...' . PHP_EOL;

try {
    $result = $services->restartExecutor->recreateWithNewImage($containerName, $check->image);
} catch (UpdateException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}

if ($result->rolledBack) {
    fwrite(STDERR, "Recreate fehlgeschlagen, automatisch auf das Backup zurückgerollt: {$result->error}" . PHP_EOL);
    exit(1);
}

echo "OK: {$result->containerName} aktualisiert und stabil (Container {$result->containerId})." . PHP_EOL;
