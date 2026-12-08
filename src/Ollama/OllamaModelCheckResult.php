<?php

declare(strict_types=1);

namespace App\Ollama;

final class OllamaModelCheckResult
{
    public function __construct(
        public readonly string $modelName,
        public readonly ?string $oldDigest,
        public readonly ?string $newDigest,
        public readonly bool $updateAvailable,
        /** Not on the instance and pull_missing is off, so nothing was downloaded. */
        public readonly bool $skippedMissing = false,
    ) {
    }
}
