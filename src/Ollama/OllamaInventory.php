<?php

declare(strict_types=1);

namespace App\Ollama;

/**
 * The quick look at an Ollama instance: which models are installed
 * (GET /api/tags). Never pulls anything. Meant for rendering the dashboard, so
 * it answers fast even when Ollama is down: short timeouts, and the last
 * answer (good or bad) is remembered for a few seconds, so a dead address costs
 * one short wait per few seconds instead of one per page view.
 */
final class OllamaInventory
{
    public function __construct(
        private readonly string $host,
        /** where the last answer is remembered; null = no caching */
        private readonly ?string $cacheFile = null,
        private readonly int $cacheSeconds = 20,
        private readonly int $connectTimeoutSeconds = 2,
        private readonly int $timeoutSeconds = 5,
    ) {
    }

    public function fetch(bool $fresh = false): OllamaInventoryResult
    {
        if (!$fresh) {
            $cached = $this->readCache();
            if ($cached !== null) {
                return $cached;
            }
        }

        $client = new OllamaClient($this->host, $this->timeoutSeconds, $this->connectTimeoutSeconds);
        try {
            $models = [];
            foreach ($client->listModels() as $model) {
                if (!isset($model['name'])) {
                    continue;
                }
                $models[] = ['name' => (string) $model['name'], 'size' => (int) ($model['size'] ?? 0), 'digest' => (string) ($model['digest'] ?? ''), 'modifiedAt' => (string) ($model['modified_at'] ?? '')];
            }
            usort($models, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
            $result = new OllamaInventoryResult($this->host, true, $models, null, time());
        } catch (OllamaClientException $e) {
            $result = new OllamaInventoryResult($this->host, false, [], self::explain($this->host, $e), time());
        }

        $this->writeCache($result);

        return $result;
    }

    /**
     * An error message a non-expert understands, with the likely fix.
     */
    public static function explain(string $host, OllamaClientException $e): string
    {
        $onLocalhost = preg_match('#^https?://(localhost|127\.\d+\.\d+\.\d+|\[?::1\]?)([:/]|$)#i', $host) === 1;

        if ($e instanceof OllamaUnreachableException) {
            $detail = str_contains($e->getMessage(), '): ') ? substr($e->getMessage(), (int) strrpos($e->getMessage(), '): ') + 3) : '';
            $text = "Ollama unter {$host} nicht erreichbar" . ($detail !== '' ? " ({$detail})" : '') . '. ';
            $text .= $onLocalhost
                ? 'Läuft Ollama auf dem Rechner, nicht in diesem Container? Dann host.docker.internal statt localhost eintragen, z.B. http://host.docker.internal:11434.'
                : 'Läuft Ollama, und stimmen Adresse und Port? Läuft es auf dem Rechner (Host), lautet die Adresse http://host.docker.internal:11434.';

            return $text;
        }

        return "Ollama unter {$host} hat mit einem Fehler geantwortet: " . $e->getMessage();
    }

    private function readCache(): ?OllamaInventoryResult
    {
        if ($this->cacheFile === null || !is_file($this->cacheFile)) {
            return null;
        }

        try {
            $data = json_decode((string) file_get_contents($this->cacheFile), true, flags: JSON_THROW_ON_ERROR);
            $result = OllamaInventoryResult::fromArray($data);
        } catch (\Throwable) {
            return null;
        }

        if ($result->host !== $this->host || time() - $result->checkedAt >= $this->cacheSeconds || $result->checkedAt > time()) {
            return null;
        }

        return $result;
    }

    private function writeCache(OllamaInventoryResult $result): void
    {
        if ($this->cacheFile === null) {
            return;
        }

        $dir = dirname($this->cacheFile);
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            return;
        }
        @file_put_contents($this->cacheFile, json_encode($result->toArray()), LOCK_EX);
    }
}
