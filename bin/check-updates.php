<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

use App\Bootstrap\Services;
use App\Config\ConfigLoader;
use App\Config\Paths;
use App\Update\UpdateAction;

$configPath = $argv[1] ?? Paths::configFile();
$services = new Services(ConfigLoader::loadFromFile($configPath), log: static fn (string $m) => fwrite(STDERR, "  [log] {$m}" . PHP_EOL));

foreach ($services->docker->listContainers(all: false) as $summary) {
    $name = ltrim($summary['Names'][0] ?? $summary['Id'], '/');

    try {
        $outcome = $services->updateRunner->run($name);
    } catch (Throwable $e) {
        echo "{$name}: FEHLER {$e->getMessage()}" . PHP_EOL;
        continue;
    }
    $check = $outcome->check;

    $label = match ($outcome->action) {
        UpdateAction::UpToDate => 'aktuell',
        UpdateAction::Pinned => 'per Digest gepinnt (kein Vergleich möglich)',
        UpdateAction::NotCheckable => 'nicht prüfbar: ' . $check->detail,
        UpdateAction::Monitored => 'UPDATE VERFÜGBAR (policy=monitor, nichts heruntergeladen)',
        UpdateAction::Pulled => 'UPDATE GEPULLT (policy=pull-only, Container unverändert)',
        UpdateAction::RecreatePending => 'UPDATE VERFÜGBAR (policy=restart, wartet auf apply-update)',
    };

    $managed = $check->composeProject !== null ? " [compose: {$check->composeProject}]" : '';
    echo "{$name} [{$check->image}] policy={$outcome->policy->value}{$managed}: {$label}" . PHP_EOL;
}
