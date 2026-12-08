<?php

declare(strict_types=1);

namespace App\Ollama;

use App\Status\StatusRepository;

/**
 * Is the installed version of each model the newest one? Compares the digest
 * Ollama reports for the installed model with the one in Ollama's registry -
 * without downloading anything. The result of the last check is stored (with
 * its time) so the dashboard can show it at once.
 */
final class OllamaModelStatus
{
    public function __construct(
        private readonly OllamaRegistry $registry,
        private readonly StatusRepository $repository,
    ) {
    }

    /**
     * Asks the registry about every installed model and stores the answers.
     * Models that are only monitored but not installed have nothing to ask.
     *
     * @param string[] $configured the monitored models
     * @param (\Closure(string): void)|null $onModel called before each registry request (progress)
     * @return array{checkedAt: int, models: array<string, array{remoteDigest: ?string, error: ?string}>} what was stored
     */
    public function check(OllamaInventoryResult $installed, array $configured, ?\Closure $onModel = null, ?int $now = null): array
    {
        $answers = [];
        $registryDown = null;

        foreach ($installed->modelNames() as $raw) {
            $name = self::normalize($raw);
            $answers[$name] = ['remoteDigest' => null, 'error' => null];

            if (!OllamaRegistry::isOllamaRegistryModel($name)) {
                $answers[$name]['error'] = 'stammt nicht aus der Ollama-Registry';
                continue;
            }
            if ($registryDown !== null) {
                $answers[$name]['error'] = $registryDown; // do not wait for a timeout per model
                continue;
            }

            if ($onModel !== null) {
                $onModel($name);
            }
            try {
                $answers[$name]['remoteDigest'] = $this->registry->digestOf($name);
            } catch (OllamaRegistryException $e) {
                $answers[$name]['error'] = $e->getMessage();
                if (str_contains($e->getMessage(), 'nicht erreichbar')) {
                    $registryDown = $e->getMessage();
                }
            }
        }

        $this->repository->saveOllamaModels($answers, $now);

        return ['checkedAt' => $now ?? time(), 'models' => $answers];
    }

    /**
     * The table: installed models first, then monitored ones that are missing.
     *
     * @param string[] $configured the monitored models
     * @param array{checkedAt: int, models: array<string, array{remoteDigest: ?string, error: ?string}>}|null $stored the last check
     * @return OllamaModelRow[]
     */
    public static function rows(OllamaInventoryResult $installed, array $configured, ?array $stored): array
    {
        $monitored = array_map(self::normalize(...), $configured);
        $rows = [];
        $seen = [];

        foreach ($installed->models as $model) {
            $name = self::normalize($model['name']);
            $seen[$name] = true;
            [$status, $reason] = self::statusOf($name, $model['digest'], $stored['models'][$name] ?? null);
            $rows[] = new OllamaModelRow($name, true, in_array($name, $monitored, true), $model['size'], $model['modifiedAt'], $model['digest'], $status, $reason);
        }
        foreach ($monitored as $name) {
            if (!isset($seen[$name])) {
                $seen[$name] = true;
                $rows[] = new OllamaModelRow($name, false, true, 0, '', '', OllamaModelRow::MISSING);
            }
        }

        return $rows;
    }

    /**
     * @param array{remoteDigest: ?string, error: ?string}|null $answer
     * @return array{0: string, 1: ?string} status and reason
     */
    private static function statusOf(string $name, string $localDigest, ?array $answer): array
    {
        if (!OllamaRegistry::isOllamaRegistryModel($name)) {
            return [OllamaModelRow::UNKNOWN, 'stammt nicht aus der Ollama-Registry'];
        }
        if ($answer === null) {
            return [OllamaModelRow::UNCHECKED, null];
        }
        if ($answer['remoteDigest'] === null) {
            return [OllamaModelRow::UNKNOWN, $answer['error'] ?? 'nicht prüfbar'];
        }

        return [self::sameDigest($localDigest, $answer['remoteDigest']) ? OllamaModelRow::CURRENT : OllamaModelRow::UPDATE, null];
    }

    public static function sameDigest(string $a, string $b): bool
    {
        return strtolower(str_replace('sha256:', '', $a)) === strtolower(str_replace('sha256:', '', $b));
    }

    /** "llama3" and "llama3:latest" are the same model. */
    public static function normalize(string $model): string
    {
        return str_contains($model, ':') && !str_ends_with($model, ':') ? $model : rtrim($model, ':') . ':latest';
    }
}
