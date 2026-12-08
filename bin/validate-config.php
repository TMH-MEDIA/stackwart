<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Config\ConfigException;
use App\Config\ConfigLoader;
use App\Config\Paths;

$path = $argv[1] ?? Paths::configFile();

try {
    $config = ConfigLoader::loadFromFile($path);
} catch (ConfigException $e) {
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}

echo "Config OK: {$path}" . PHP_EOL;
echo "  check_interval: {$config->checkIntervalSeconds}s" . PHP_EOL;
echo "  default policy: {$config->defaultPolicy->value}" . PHP_EOL;
echo '  notify channels: ' . count($config->notifyChannels) . PHP_EOL;
echo '  backup: ' . ($config->backupEnabled ? "enabled (path={$config->backupPath}, retention={$config->backupRetentionDays}d)" : 'disabled') . PHP_EOL;
echo '  container overrides: ' . count($config->containerPolicies) . PHP_EOL;
foreach ($config->containerPolicies as $name => $policy) {
    echo "    - {$name}: {$policy->value}" . PHP_EOL;
}
echo '  ollama: ' . ($config->ollamaEnabled ? 'enabled (' . implode(', ', $config->ollamaModels) . ")" : 'disabled') . PHP_EOL;

exit(0);
