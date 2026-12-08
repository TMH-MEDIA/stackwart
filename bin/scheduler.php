<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Bootstrap\Services;
use App\Config\ConfigLoader;
use App\Config\Paths;

$args = array_values(array_filter(array_slice($argv, 1), static fn (string $a) => !str_starts_with($a, '--')));
$configPath = $args[0] ?? Paths::configFile();
$once = in_array('--once', $argv, true);

// Rebuilt for every tick on purpose: whatever is changed in the dashboard
// (policies, intervals, Ollama models, notification channels) or in
// config.yaml takes effect on the next tick without restarting this process.
$build = static fn (): Services => new Services(
    ConfigLoader::loadFromFile($configPath),
    log: static fn (string $m) => fwrite(STDERR, "[scheduler] {$m}" . PHP_EOL),
    // update runs ordered for later are started as a separate process that needs the same file
    configPath: realpath($configPath) ?: $configPath,
);

if ($once) {
    $build()->scheduler->tick();
    echo 'Scheduler tick done.' . PHP_EOL;
    exit(0);
}

$pollSeconds = 60;
$services = $build();
echo "Scheduler started (poll every {$pollSeconds}s, check_interval={$services->settings->checkIntervalSeconds()}s, "
    . 'ollama_check_interval=' . ($services->config->ollamaEnabled ? $services->settings->ollamaCheckIntervalSeconds() . 's' : 'disabled')
    . ', default_policy=' . $services->config->defaultPolicy->value
    . ', auto_apply_restart=' . ($services->settings->autoApplyRestart() ? 'true' : 'false') . ')' . PHP_EOL;

while (true) {
    try {
        $services = $build();
        $services->scheduler->tick();
    } catch (Throwable $e) {
        fwrite(STDERR, 'scheduler tick failed: ' . $e->getMessage() . PHP_EOL);
    }

    sleep($pollSeconds);
}
