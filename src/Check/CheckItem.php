<?php

declare(strict_types=1);

namespace App\Check;

/**
 * The result of one point of the system check: a status, what was found in one line, a plain
 * explanation of what it means and - when something is not fine - what to do about it.
 */
final class CheckItem
{
    public const OK = 'ok';
    public const WARN = 'warn';
    public const ERROR = 'error';
    /** not applicable (a service that is not set up) - neither good nor bad */
    public const SKIPPED = 'skipped';

    public function __construct(
        public readonly string $id,
        public readonly string $title,
        public readonly string $status,
        /** one line: what was found ("Docker 29.0 (API 1.51), 12 Container") */
        public readonly string $summary,
        /** plain explanation of what this point means / what is wrong */
        public readonly string $explanation = '',
        /** what to do - empty when everything is fine */
        public readonly string $remedy = '',
    ) {
    }

    public function isProblem(): bool
    {
        return $this->status === self::WARN || $this->status === self::ERROR;
    }

    /**
     * @return array{id: string, title: string, status: string, summary: string, explanation: string, remedy: string}
     */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    /**
     * @param array<string, mixed> $d
     */
    public static function fromArray(array $d): self
    {
        return new self((string) $d['id'], (string) $d['title'], (string) $d['status'], (string) $d['summary'], (string) ($d['explanation'] ?? ''), (string) ($d['remedy'] ?? ''));
    }

    public function with(?string $summary = null, ?string $explanation = null, ?string $remedy = null): self
    {
        return new self($this->id, $this->title, $this->status, $summary ?? $this->summary, $explanation ?? $this->explanation, $remedy ?? $this->remedy);
    }
}
