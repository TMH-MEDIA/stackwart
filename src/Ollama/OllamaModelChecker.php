<?php

declare(strict_types=1);

namespace App\Ollama;

final class OllamaModelChecker
{
    public function __construct(
        private readonly OllamaClient $ollama,
        private readonly bool $pullMissing = false,
    ) {
    }

    /**
     * Pull-then-compare, same approach as the Docker update checker:
     * Ollama's own server-update does NOT update already-pulled models, so
     * this is the only way to know whether e.g. "llama3.1" has a newer
     * version than what's stored locally.
     *
     * A model that isn't on the instance yet is only downloaded when
     * pullMissing is on - otherwise a typo or placeholder name in the config
     * would silently start a multi-GB download.
     */
    public function check(string $modelName): OllamaModelCheckResult
    {
        $oldDigest = $this->findDigest($modelName);

        if ($oldDigest === null && !$this->pullMissing) {
            return new OllamaModelCheckResult($modelName, null, null, false, skippedMissing: true);
        }

        $this->ollama->pullModel($modelName);

        $newDigest = $this->findDigest($modelName);

        return new OllamaModelCheckResult($modelName, $oldDigest, $newDigest, $oldDigest !== $newDigest);
    }

    private function findDigest(string $modelName): ?string
    {
        $normalized = $this->normalize($modelName);

        foreach ($this->ollama->listModels() as $model) {
            if ($this->normalize($model['name']) === $normalized) {
                return $model['digest'];
            }
        }

        return null;
    }

    private function normalize(string $modelName): string
    {
        return str_contains($modelName, ':') ? $modelName : $modelName . ':latest';
    }
}
