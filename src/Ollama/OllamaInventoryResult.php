<?php

declare(strict_types=1);

namespace App\Ollama;

/**
 * What Ollama's quick model list (GET /api/tags) said - or why there is no answer.
 */
final class OllamaInventoryResult
{
    /**
     * @param array<int, array{name: string, size: int, digest: string, modifiedAt: string}> $models the installed models
     */
    public function __construct(
        public readonly string $host,
        public readonly bool $reachable,
        public readonly array $models,
        /** readable explanation (German) when not reachable */
        public readonly ?string $error,
        public readonly int $checkedAt,
    ) {
    }

    /**
     * @return string[]
     */
    public function modelNames(): array
    {
        return array_map(static fn (array $m): string => $m['name'], $this->models);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'host' => $this->host,
            'reachable' => $this->reachable,
            'models' => $this->models,
            'error' => $this->error,
            'checkedAt' => $this->checkedAt,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) $data['host'],
            (bool) $data['reachable'],
            array_values(array_map(
                static fn (array $m): array => ['name' => (string) $m['name'], 'size' => (int) $m['size'], 'digest' => (string) $m['digest'], 'modifiedAt' => (string) ($m['modifiedAt'] ?? '')],
                (array) $data['models'],
            )),
            isset($data['error']) ? (string) $data['error'] : null,
            (int) $data['checkedAt'],
        );
    }
}
