<?php

declare(strict_types=1);

namespace App\Dashboard;

use App\Config\ConfigLoader;
use App\Ollama\OllamaInventoryResult;
use App\Ollama\OllamaModelStatus;
use App\Storage\SettingsRepository;

/**
 * The Ollama part of the dashboard's settings: switch on/off, address, the
 * list of monitored models. Everything is stored as a dashboard override (the
 * dashboard wins over config.yaml, which is only the starting value).
 */
final class OllamaSettings
{
    public function __construct(
        private readonly SettingsRepository $settings,
    ) {
    }

    /**
     * @throws \RuntimeException with a message for the user if an entry is invalid
     */
    /**
     * The address as it is stored: trimmed, no trailing slash, the default when left empty.
     *
     * @throws \RuntimeException with a message for the user if it is not an http(s) address
     */
    public static function cleanHost(string $host): string
    {
        $host = rtrim(trim($host), '/');
        if ($host === '') {
            $host = ConfigLoader::DEFAULT_OLLAMA_HOST;
        }
        if (preg_match('#^https?://[^\s/?\#]+(/\S*)?$#', $host) !== 1) {
            throw new \RuntimeException('Die Ollama-Adresse muss mit http:// oder https:// beginnen, z.B. ' . ConfigLoader::DEFAULT_OLLAMA_HOST);
        }

        return $host;
    }

    /**
     * The setup assistant's choice: monitor exactly the ticked models of those installed
     * (and switch the monitoring on). Nothing is downloaded.
     *
     * @param string[] $selected names as ticked on the page
     * @throws \RuntimeException with a message for the user
     */
    public function adoptSelected(OllamaInventoryResult $installed, array $selected, bool $autoPull): string
    {
        if (!$installed->reachable) {
            throw new \RuntimeException((string) $installed->error);
        }

        $wanted = array_map(OllamaModelStatus::normalize(...), array_map('strval', $selected));
        $models = [];
        foreach ($installed->modelNames() as $name) {
            if (in_array(OllamaModelStatus::normalize($name), $wanted, true)) {
                $models[] = $name; // only what is really installed, whatever the form said
            }
        }
        if ($models === []) {
            throw new \RuntimeException('Bitte mindestens ein Modell ankreuzen - oder überspringe diesen Schritt.');
        }

        $this->settings->setOllamaHost($installed->host);
        $this->settings->setOllamaEnabled(true);
        $this->settings->setOllamaModels($models);
        $this->settings->setOllamaAutoPull($autoPull);

        return count($models) . ' Modell(e) werden überwacht. Es wurde nichts heruntergeladen.';
    }

    /**
     * @throws \RuntimeException with a message for the user if an entry is invalid
     */
    public function save(bool $enabled, string $host, string $modelsText, bool $pullMissing, bool $autoPull = false): string
    {
        $host = self::cleanHost($host);

        $models = [];
        foreach (preg_split('/\r\n|\r|\n/', $modelsText) ?: [] as $line) {
            $model = trim($line);
            if ($model === '') {
                continue;
            }
            if (!preg_match('#^[A-Za-z0-9][A-Za-z0-9._:/-]*$#', $model)) {
                throw new \RuntimeException("Ungültiger Modellname \"{$model}\" (erlaubt: Buchstaben, Ziffern und . _ : / -).");
            }
            $models[$model] = $model;
        }

        $this->settings->setOllamaEnabled($enabled);
        $this->settings->setOllamaHost($host);
        $this->settings->setOllamaModels(array_values($models));
        $this->settings->setOllamaPullMissing($pullMissing);
        $this->settings->setOllamaAutoPull($autoPull);

        return 'Ollama-Einstellungen gespeichert (' . ($enabled ? 'Überwachung an' : 'Überwachung aus') . ', ' . count($models) . ' Modelle).';
    }

    /**
     * Adds the models that are installed on the Ollama instance to the list of
     * monitored models (what is listed already stays).
     *
     * @throws \RuntimeException if Ollama could not be asked or has no models
     */
    public function adoptInstalled(OllamaInventoryResult $installed): string
    {
        if (!$installed->reachable) {
            throw new \RuntimeException((string) $installed->error);
        }
        if ($installed->models === []) {
            throw new \RuntimeException("Auf {$installed->host} sind keine Modelle installiert - es gibt nichts zu übernehmen.");
        }

        $current = $this->settings->ollamaModels();
        $known = array_map(self::normalize(...), $current);

        $added = [];
        foreach ($installed->modelNames() as $name) {
            if (!in_array(self::normalize($name), $known, true)) {
                $current[] = $name;
                $known[] = self::normalize($name);
                $added[] = $name;
            }
        }
        if ($added === []) {
            return 'Alle installierten Modelle stehen schon in der Liste.';
        }

        $this->settings->setOllamaModels($current);

        return count($added) . ' Modell(e) übernommen: ' . implode(', ', $added) . '. Entferne in der Liste, was du nicht überwachen willst, und speichere.';
    }

    private static function normalize(string $model): string
    {
        return str_contains($model, ':') ? $model : $model . ':latest';
    }
}
