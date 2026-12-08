<?php

declare(strict_types=1);

namespace App\Task;

use App\Ollama\OllamaInventory;
use App\Ollama\OllamaModelRow;
use App\Ollama\OllamaModelStatus;

/**
 * "Jetzt auf neue Staende pruefen": compares every installed model with the
 * registry (seconds, nothing is downloaded) and stores the result.
 */
final class OllamaStatusTask
{
    /**
     * @param string[] $configured
     * @return string the summary text
     * @throws \RuntimeException if Ollama cannot be asked
     */
    public static function run(OllamaInventory $inventory, OllamaModelStatus $status, array $configured, TaskReporter $reporter): string
    {
        $installed = $inventory->fetch(fresh: true);
        if (!$installed->reachable) {
            throw new \RuntimeException((string) $installed->error);
        }
        if ($installed->models === []) {
            return 'Auf dieser Ollama-Instanz ist noch kein Modell installiert.';
        }

        $stored = $status->check($installed, $configured);

        $counts = [OllamaModelRow::CURRENT => 0, OllamaModelRow::UPDATE => 0, OllamaModelRow::UNKNOWN => 0];
        foreach (OllamaModelStatus::rows($installed, $configured, $stored) as $row) {
            if ($row->installed && isset($counts[$row->status])) {
                $counts[$row->status]++;
            }
        }

        $parts = [];
        foreach ([OllamaModelRow::CURRENT => 'aktuell', OllamaModelRow::UPDATE => 'neuer Stand verfügbar', OllamaModelRow::UNKNOWN => 'nicht prüfbar'] as $key => $label) {
            if ($counts[$key] > 0) {
                $parts[] = "{$counts[$key]} {$label}";
            }
        }

        return count($installed->models) . ' Modell(e) geprüft: ' . implode(', ', $parts) . '.';
    }
}
