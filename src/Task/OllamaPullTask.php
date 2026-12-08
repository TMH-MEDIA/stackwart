<?php

declare(strict_types=1);

namespace App\Task;

use App\Ollama\OllamaClient;
use App\Ollama\OllamaClientException;
use App\Ollama\OllamaInventory;
use App\Ollama\OllamaModelStatus;
use App\Ollama\OllamaPullProgress;
use App\Ollama\OllamaUnreachableException;

/**
 * Downloads the given models, one after the other, and reports the progress of
 * each into the task file. Afterwards the status of all models is determined
 * anew, so the dashboard shows "aktuell" without another check.
 */
final class OllamaPullTask
{
    /**
     * @param string[] $models name:tag
     * @param string[] $configured the monitored models (for the new status)
     * @return string the summary text
     * @throws \RuntimeException if Ollama cannot be reached (the remaining models are not tried)
     */
    public static function run(OllamaClient $client, OllamaInventory $inventory, OllamaModelStatus $status, array $models, array $configured, TaskReporter $reporter): string
    {
        if ($models === []) {
            return 'Es war kein Modell zum Laden angegeben.';
        }

        $reporter->setItems($models);
        $loaded = 0;
        $failed = 0;
        $aborted = null;

        foreach ($models as $i => $model) {
            $reporter->update($model, 'running', 'wird gestartet');
            $progress = new OllamaPullProgress();
            $lastWrite = 0.0;

            try {
                $client->pullModelWithProgress($model, function (array $line) use ($progress, $reporter, $model, &$lastWrite): void {
                    $progress->feed($line);
                    $now = microtime(true);
                    if ($now - $lastWrite >= 1.0) { // the task file is read by the page - once a second is plenty
                        $lastWrite = $now;
                        $reporter->update($model, 'running', $progress->describe());
                    }
                });
                $reporter->update($model, 'done', 'geladen');
                $loaded++;
            } catch (OllamaUnreachableException $e) {
                $aborted = 'Ollama nicht mehr erreichbar oder die Verbindung ist abgebrochen (' . $e->getMessage() . ')';
                $reporter->update($model, 'failed', 'abgebrochen: ' . $aborted);
                $failed++;
                foreach (array_slice($models, $i + 1) as $rest) {
                    $reporter->update($rest, 'skipped', 'nicht geladen, vorheriger Abbruch');
                }
                break;
            } catch (OllamaClientException $e) {
                $reporter->update($model, 'failed', self::readable($e->getMessage()));
                $failed++;
            }
        }

        // what is current now? (a failed re-check must not turn a successful download into a failure)
        try {
            $installed = $inventory->fetch(fresh: true);
            if ($installed->reachable) {
                $status->check($installed, $configured);
            }
        } catch (\Throwable) {
        }

        if ($aborted !== null) {
            throw new \RuntimeException(($loaded > 0 ? "{$loaded} Modell(e) geladen, dann Abbruch: " : 'Abbruch: ') . $aborted);
        }

        return "{$loaded} Modell(e) geladen" . ($failed > 0 ? ", {$failed} mit Fehler" : '') . '.';
    }

    private static function readable(string $message): string
    {
        $message = (string) preg_replace('/^Ollama API error[^:]*: /', '', $message);

        return str_contains($message, 'file does not exist')
            ? 'Das Modell gibt es in der Ollama-Registry nicht (Name oder Tag falsch geschrieben?)'
            : $message;
    }
}
