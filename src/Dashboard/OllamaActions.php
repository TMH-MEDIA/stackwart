<?php

declare(strict_types=1);

namespace App\Dashboard;

use App\Ollama\OllamaInventoryResult;
use App\Ollama\OllamaModelRow;
use App\Ollama\OllamaModelStatus;

/**
 * What the buttons of the "KI-Modelle" card ask for, checked before a
 * download is started.
 */
final class OllamaActions
{
    /**
     * A model name as typed by a person ("llama3.2:3b", "someone/model") - the
     * pull runs in a background process, so only a safe shape is let through.
     *
     * @throws \RuntimeException with a message for the user
     */
    public static function validModelName(string $input): string
    {
        $name = trim($input);
        if ($name === '') {
            throw new \RuntimeException('Bitte einen Modellnamen eintragen, z.B. llama3.2:3b.');
        }
        if (strlen($name) > 200 || preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/-]*$#', $name) !== 1 || str_contains($name, '..')) {
            throw new \RuntimeException("Ungültiger Modellname \"{$name}\" (erlaubt: Buchstaben, Ziffern und . _ : / -).");
        }

        return OllamaModelStatus::normalize($name);
    }

    /**
     * The installed models for which the last check found a newer version.
     *
     * @param string[] $configured
     * @param array{checkedAt: int, models: array<string, array{remoteDigest: ?string, error: ?string}>}|null $stored
     * @return string[] name:tag
     */
    public static function modelsWithUpdate(OllamaInventoryResult $installed, array $configured, ?array $stored): array
    {
        $names = [];
        foreach (OllamaModelStatus::rows($installed, $configured, $stored) as $row) {
            if ($row->installed && $row->status === OllamaModelRow::UPDATE) {
                $names[] = $row->name;
            }
        }

        return $names;
    }

    /**
     * Roughly what an update of these models downloads: at most the size of their
     * current versions (a new version of a model is usually about as big).
     *
     * @param string[] $names name:tag
     */
    public static function approximateBytes(OllamaInventoryResult $installed, array $names): int
    {
        $total = 0;
        foreach ($installed->models as $model) {
            if (in_array(OllamaModelStatus::normalize($model['name']), $names, true)) {
                $total += $model['size'];
            }
        }

        return $total;
    }
}
