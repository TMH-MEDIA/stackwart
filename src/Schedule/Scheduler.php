<?php

declare(strict_types=1);

namespace App\Schedule;

use App\Config\Config;
use App\Config\ContainerPolicy;
use App\Docker\DockerDesktopStatus;
use App\Notify\NotificationService;
use App\Ollama\OllamaInventory;
use App\Ollama\OllamaModelChecker;
use App\Ollama\OllamaModelRow;
use App\Ollama\OllamaModelStatus;
use App\Plan\PlannedRunService;
use App\Status\StatusService;
use App\Storage\Database;
use App\Storage\SettingsRepository;
use App\Update\RestartExecutor;
use App\Update\UpdateCheckResult;
use App\Update\UpdateOutcome;

final class Scheduler
{
    public function __construct(
        private readonly StatusService $status,
        private readonly RestartExecutor $restartExecutor,
        private readonly OllamaModelChecker $ollamaChecker,
        private readonly Config $config,
        private readonly SettingsRepository $settings,
        private readonly Database $db,
        /** starts update runs the user ordered for later; null = no such feature (tests) */
        private readonly ?PlannedRunService $plannedRuns = null,
        /** the registry check (nothing is downloaded) used while automatic downloads are off */
        private readonly ?OllamaModelStatus $ollamaStatus = null,
        private readonly ?OllamaInventory $ollamaInventory = null,
        /** true while Stackwart replaces itself: an update run started now would be cut off */
        private readonly ?\Closure $selfUpdating = null,
    ) {
    }

    /**
     * One scheduling pass: runs whichever checks are due based on the
     * configured intervals and the last-run timestamps in SQLite. Safe to
     * call repeatedly/often (e.g. every minute from a sleep loop) - it does
     * nothing on ticks where nothing is due yet.
     */
    public function tick(): void
    {
        $now = time();
        SchedulerHeartbeat::record($this->db, $now); // sign of life for the system check

        if ($this->selfUpdating !== null && ($this->selfUpdating)()) {
            return; // the next tick is made by the new version
        }

        try {
            $this->plannedRuns?->tick($now);
        } catch (\Throwable $e) {
            error_log('planned update run failed to start: ' . $e->getMessage());
        }

        if ($now - $this->lastRunAt('containers') >= $this->settings->checkIntervalSeconds()) {
            $this->checkContainers();
            $this->recordRun('containers', $now);
        }

        if (!$this->config->ollamaEnabled) {
            // So that switching Ollama on (in the dashboard, say) starts the clock instead of
            // setting off a check of every model - which downloads the ones that have an update -
            // within the minute. The first automatic check comes one interval later; "Nach
            // Updates suchen" in the dashboard does it on demand.
            $this->recordRun('ollama', $now);
        } elseif ($this->lastRunAt('ollama') === 0) {
            $this->recordRun('ollama', $now);
        } elseif ($now - $this->lastRunAt('ollama') >= $this->settings->ollamaCheckIntervalSeconds()) {
            $this->checkOllamaModels();
            $this->recordRun('ollama', $now);
        }
    }

    private function checkContainers(): void
    {
        $notifier = new NotificationService($this->settings->notifyChannels());

        // The same check the dashboard's "Jetzt pruefen" runs - its result is
        // stored too, so the dashboard shows what the scheduler found.
        $result = $this->status->refresh(function (string $name, ?UpdateOutcome $outcome, ?\Throwable $error) use ($notifier): void {
            if ($error !== null) {
                $notifier->send('Stackwart: Fehler', "{$name}: {$error->getMessage()}");

                return;
            }

            $this->notifyVersion($notifier, $name, $outcome->check);

            if (!$outcome->check->updateAvailable) {
                return; // up to date, pinned by digest, or not checkable: nothing to report
            }

            match ($outcome->policy) {
                ContainerPolicy::Restart => $this->handleRestartPolicyUpdate($notifier, $name, $outcome->check),
                ContainerPolicy::PullOnly => $notifier->send(
                    'Stackwart: Image gepullt',
                    "{$name}: neues Image gepullt ({$outcome->check->image}), Container unverändert (policy=pull-only).",
                ),
                ContainerPolicy::Monitor => $notifier->send(
                    'Stackwart: Update verfügbar',
                    "{$name}: Update verfügbar ({$outcome->check->image}), nur beobachtet (policy=monitor).",
                ),
            };
        });

        if ($result->dockerDesktop !== null) {
            $this->notifyDockerDesktop($notifier, $result->dockerDesktop);
        }
    }

    /**
     * A newer version of a container's image exists. Told once per distinct
     * finding - not on every daily check until someone acts on it.
     */
    private function notifyVersion(NotificationService $notifier, string $name, UpdateCheckResult $check): void
    {
        $version = $check->version;
        if ($version === null || !$version->hasAnything()) {
            return;
        }

        $finding = ($version->newer ?? '-') . '|' . ($version->newerMajor ?? '-');
        if ($this->settings->lastNotifiedVersion($name) === $finding) {
            return;
        }

        $lines = [];
        if ($version->newer !== null) {
            $lines[] = "{$name}: neue Version {$version->newer} verfügbar (läuft: {$version->current}).";
            $lines[] = $check->composeProject !== null
                ? "Von Compose verwaltet (Projekt \"{$check->composeProject}\") - bitte über das Compose-Setup aktualisieren."
                : 'Im Dashboard unter "Update-Plan" übernehmen.';
        }
        if ($version->newerMajor !== null) {
            $lines[] = "{$name}: es gibt auch eine neue Hauptversion ({$version->newerMajor}) - die wird nicht automatisch angeboten, bitte bewusst prüfen.";
        }

        if ($notifier->send('Stackwart: neue Version', implode("\n", $lines)) === []) {
            $this->settings->setLastNotifiedVersion($name, $finding);
        }
    }

    /**
     * Once per new version - not on every daily check until someone installs it.
     */
    private function notifyDockerDesktop(NotificationService $notifier, DockerDesktopStatus $desktop): void
    {
        if (!$desktop->updateAvailable || $desktop->latestVersion === null) {
            return;
        }
        if ($this->settings->lastNotifiedDockerDesktopVersion() === $desktop->latestVersion) {
            return;
        }

        $errors = $notifier->send(
            'Stackwart: Docker Desktop Update',
            "Docker Desktop {$desktop->installedVersion} -> {$desktop->latestVersion} verfügbar (veröffentlicht {$desktop->latestReleased}). "
            . 'Beim Update starten Docker und ALLE Container neu - Hinweise dazu stehen im Dashboard.',
        );

        // only count it as told if it actually went out, otherwise try again next time
        if ($errors === []) {
            $this->settings->setLastNotifiedDockerDesktopVersion($desktop->latestVersion);
        }
    }

    private function handleRestartPolicyUpdate(NotificationService $notifier, string $name, UpdateCheckResult $check): void
    {
        $newImage = $check->image;

        // The scheduler can't replace the container it is itself running in.
        if ($check->isSelf) {
            $notifier->send(
                'Stackwart: Update verfügbar',
                "{$name}: Update verfügbar ({$newImage}) - das ist der Container, in dem Stackwart selbst läuft; er kann sich nicht selbst ersetzen (docker pull + Container neu starten).",
            );

            return;
        }

        // Recreating a Compose-managed container outside Compose gets undone
        // by the next `compose up` (its config hash no longer matches), and
        // setups that manage their versions through Compose files do exactly that - so
        // never auto-apply there, only report.
        if ($check->composeProject !== null) {
            $notifier->send(
                'Stackwart: Update verfügbar',
                "{$name}: Update verfügbar ({$newImage}), aber von Compose verwaltet (Projekt \"{$check->composeProject}\") - Update bitte über das Compose-Setup, nicht automatisch.",
            );

            return;
        }

        if (!$this->settings->autoApplyRestart()) {
            $notifier->send(
                'Stackwart: Update verfügbar',
                "{$name}: Update verfügbar ({$newImage}) - im Dashboard bestätigen (automatisches Anwenden ist deaktiviert).",
            );

            return;
        }

        try {
            $result = $this->restartExecutor->recreateWithNewImage($name, $newImage);
        } catch (\Throwable $e) {
            $notifier->send('Stackwart: Update fehlgeschlagen', "{$name}: {$e->getMessage()}");

            return;
        }

        $notifier->send(
            $result->rolledBack ? 'Stackwart: Update fehlgeschlagen' : 'Stackwart: aktualisiert',
            $result->rolledBack
                ? "{$name}: Update fehlgeschlagen, automatisch zurückgerollt ({$result->error})"
                : "{$name}: erfolgreich aktualisiert auf {$newImage}",
        );
    }

    /**
     * Automatic downloads are OFF by default: the scheduler then only compares the
     * installed models with the registry (nothing is downloaded) and tells once per
     * finding that a new version exists. Downloading is a click in the dashboard.
     */
    private function reportOllamaUpdates(): void
    {
        if ($this->ollamaStatus === null || $this->ollamaInventory === null) {
            return;
        }

        $notifier = new NotificationService($this->settings->notifyChannels());
        $installed = $this->ollamaInventory->fetch(fresh: true);
        if (!$installed->reachable) {
            $notifier->send('Stackwart: Ollama-Fehler', (string) $installed->error);

            return;
        }

        $stored = $this->ollamaStatus->check($installed, $this->config->ollamaModels);

        $lines = [];
        $findings = [];
        foreach (OllamaModelStatus::rows($installed, $this->config->ollamaModels, $stored) as $row) {
            if (!$row->installed || !$row->configured || $row->status !== OllamaModelRow::UPDATE) {
                continue;
            }
            $finding = (string) ($stored['models'][$row->name]['remoteDigest'] ?? '');
            if ($this->settings->lastNotifiedVersion('ollama:' . $row->name) === $finding) {
                continue; // told already
            }
            $lines[] = "neuer Stand für {$row->name} verfügbar - im Dashboard aktualisieren";
            $findings[$row->name] = $finding;
        }

        if ($lines !== [] && $notifier->send('Stackwart: neuer Modell-Stand', implode("\n", $lines)) === []) {
            foreach ($findings as $name => $finding) {
                $this->settings->setLastNotifiedVersion('ollama:' . $name, $finding);
            }
        }
    }

    private function checkOllamaModels(): void
    {
        if (!$this->config->ollamaAutoPull) {
            $this->reportOllamaUpdates();

            return;
        }

        $notifier = new NotificationService($this->settings->notifyChannels());

        $skipped = [];
        foreach ($this->config->ollamaModels as $model) {
            try {
                $result = $this->ollamaChecker->check($model);
            } catch (\Throwable $e) {
                $notifier->send('Stackwart: Ollama-Fehler', "{$model}: {$e->getMessage()}");
                continue;
            }

            if ($result->skippedMissing) {
                $skipped[] = $model;
            } elseif ($result->updateAvailable) {
                $notifier->send('Stackwart: Ollama-Modell aktualisiert', "{$model}: {$result->oldDigest} -> {$result->newDigest}");
            }
        }

        if ($skipped !== []) {
            $notifier->send(
                'Stackwart: Ollama-Modelle nicht vorhanden',
                implode(', ', $skipped) . ' - auf der Ollama-Instanz nicht vorhanden und deshalb übersprungen (ollama_models.pull_missing ist aus).',
            );
        }
    }

    private function lastRunAt(string $key): int
    {
        $stmt = $this->db->pdo->prepare('SELECT last_run_at FROM schedule_state WHERE key = :key');
        $stmt->execute(['key' => $key]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? 0 : (int) $row['last_run_at'];
    }

    private function recordRun(string $key, int $timestamp): void
    {
        $stmt = $this->db->pdo->prepare(
            'INSERT INTO schedule_state (key, last_run_at) VALUES (:key, :ts) '
            . 'ON CONFLICT(key) DO UPDATE SET last_run_at = excluded.last_run_at',
        );
        $stmt->execute(['key' => $key, 'ts' => $timestamp]);
    }
}
