<?php

declare(strict_types=1);

namespace App\Compose;

use App\Docker\ImagePuller;
use App\Restore\RestoreService;
use App\Update\RestartExecutor;
use App\Update\UpdateException;
use App\Update\UpdateSteps;

/**
 * Puts a new version into compose-managed services the way a person would
 * do it by hand - but with a net under it:
 *
 *   1. everything is checked first (files writable and still as previewed,
 *      images downloadable) - a problem here changes NOTHING;
 *   2. copies of the files that will be edited are kept;
 *   3. the version is written into the files, so the setup says what runs;
 *   4. each service is recreated with the new image (backup of its data,
 *      health check, stability window - see RestartExecutor);
 *   5. if any service fails, the files are put back and every service that
 *      was already updated goes back to its backup from before the update.
 *
 * Services that read the same variable (n8n and its bridges) are one group:
 * either all of them move or none.
 */
final class ComposeApplier
{
    public function __construct(
        private readonly RestartExecutor $executor,
        private readonly RestoreService $restore,
        private readonly ImagePuller $puller,
        private readonly string $backupRoot,
        private readonly ?\Closure $log = null,
        private readonly ?StackBridge $bridge = null,
    ) {
    }

    /**
     * @param array<string, ComposePlan> $plans container name => plan; all of one group
     * @throws UpdateException if a precondition fails (nothing was changed)
     */
    public function apply(array $plans): ComposeApplyResult
    {
        if ($plans === []) {
            throw new UpdateException('Es gibt nichts anzuwenden.');
        }

        $changes = [];
        foreach ($plans as $name => $plan) {
            if (!$plan->canApply()) {
                throw new UpdateException("\"{$name}\" kann nicht angewendet werden: " . implode(' ', $plan->blockers));
            }
            foreach ($plan->changes as $change) {
                $changes[$change->key()] = $change;
            }
        }

        // 1. check everything before touching anything
        foreach ($changes as $change) {
            $error = ChangeWriter::check($change);
            if ($error !== null) {
                throw new UpdateException($error . ' Es wurde nichts verändert.');
            }
        }
        if ($this->bridge !== null) {
            // the setup's folder is reached through a copy: prove the host folder can be written (an unchanged file goes back)
            try {
                $this->bridge->push(array_map(static fn (Change $c) => $c->file, array_values($changes)));
            } catch (\Throwable $e) {
                throw new UpdateException("Der Compose-Ordner lässt sich nicht beschreiben: {$e->getMessage()} Es wurde nichts verändert.", previous: $e);
            }
        }
        $images = array_values(array_unique(array_map(static fn (ComposePlan $p) => (string) $p->targetImage, $plans)));
        $this->executor->announce(UpdateSteps::PULL);
        foreach ($images as $image) {
            $this->say("lade {$image}");
            try {
                $this->puller->pull($image);
            } catch (\Throwable $e) {
                throw new UpdateException("Image {$image} konnte nicht geladen werden: {$e->getMessage()} Es wurde nichts verändert.", previous: $e);
            }
        }

        // 2. keep copies of the files
        $backupDir = $this->backupFiles($changes, (string) reset($plans)->project);

        // 3. the setup now says the new version
        $written = [];
        try {
            foreach ($changes as $change) {
                ChangeWriter::apply($change);
                $written[] = $change;
            }
            $this->bridge?->push(array_map(static fn (Change $c) => $c->file, $written));
        } catch (\Throwable $e) {
            $notRestored = $this->restoreFiles($backupDir);

            throw new UpdateException("Schreiben der Version fehlgeschlagen, Dateien zurückgesetzt: {$e->getMessage()} " . implode(' ', $notRestored), previous: $e);
        }

        // 4. recreate every service of the group
        $done = [];
        $failure = null;
        foreach ($plans as $name => $plan) {
            $this->say("{$name}: neu anlegen mit {$plan->targetImage}");
            try {
                $result = $this->executor->recreateWithNewImage($name, (string) $plan->targetImage);
            } catch (\Throwable $e) {
                $failure = "{$name}: {$e->getMessage()}";
                break;
            }
            if ($result->rolledBack) {
                $failure = "{$name}: {$result->error}";
                break;
            }
            $done[$name] = $result->backupId;
        }

        if ($failure === null) {
            return new ComposeApplyResult(true, array_keys($done), [], [], $backupDir);
        }

        // 5. back to how it was
        $problems = [$failure];
        $manual = $this->restoreFiles($backupDir);
        foreach ($done as $name => $backupId) {
            try {
                $this->restore->restoreContainer($name, $backupId);
            } catch (\Throwable $e) {
                $manual[] = "{$name} konnte nicht automatisch zurückgesetzt werden ({$e->getMessage()}) - bitte aus dem Backup #{$backupId} im Dashboard wiederherstellen.";
            }
        }

        return new ComposeApplyResult(false, [], $problems, $manual, $backupDir);
    }

    /**
     * @param array<string, Change> $changes
     */
    private function backupFiles(array $changes, string $project): string
    {
        $dir = rtrim($this->backupRoot, '/') . '/' . date('Ymd-His') . '-' . preg_replace('/[^A-Za-z0-9_.-]/', '_', $project);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new UpdateException("Sicherungsordner {$dir} konnte nicht angelegt werden. Es wurde nichts verändert.");
        }

        $manifest = [];
        foreach (array_values(array_unique(array_map(static fn (Change $c) => $c->file, $changes))) as $i => $file) {
            $copy = $dir . '/' . $i . '-' . basename($file);
            if (!copy($file, $copy)) {
                throw new UpdateException("Sicherungskopie von {$file} fehlgeschlagen. Es wurde nichts verändert.");
            }
            $manifest[$copy] = $file;
        }
        file_put_contents($dir . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return $dir;
    }

    /**
     * @return string[] files that could not be put back (the copy is named so it can be done by hand)
     */
    private function restoreFiles(string $backupDir): array
    {
        $failed = [];
        $manifest = json_decode((string) @file_get_contents($backupDir . '/manifest.json'), true) ?: [];
        foreach ($manifest as $copy => $original) {
            if (!@copy($copy, $original)) {
                $failed[] = "Die Datei {$original} konnte nicht zurückgesetzt werden - die Kopie von vorher liegt in {$copy}.";
            }
        }
        if ($this->bridge !== null && $manifest !== []) {
            try {
                $this->bridge->push(array_values($manifest));
            } catch (\Throwable $e) {
                $failed[] = "Die Dateien im Compose-Ordner konnten nicht zurückgesetzt werden ({$e->getMessage()}) - die Kopien von vorher liegen in {$backupDir}.";
            }
        }

        return $failed;
    }

    private function say(string $message): void
    {
        if ($this->log !== null) {
            ($this->log)($message);
        }
    }
}
