<?php

declare(strict_types=1);

namespace App\Ollama;

/**
 * One line of the dashboard's "KI-Modelle" table: what is installed, what is
 * monitored, and what the last registry check said.
 */
final class OllamaModelRow
{
    public const CURRENT = 'current';
    public const UPDATE = 'update';
    /** could not be checked (offline, private model, ...): see $reason */
    public const UNKNOWN = 'unknown';
    /** monitored, but not on the Ollama instance */
    public const MISSING = 'missing';
    /** installed, but never checked */
    public const UNCHECKED = 'unchecked';

    public function __construct(
        /** name:tag */
        public readonly string $name,
        public readonly bool $installed,
        public readonly bool $configured,
        public readonly int $size,
        public readonly string $modifiedAt,
        public readonly string $digest,
        public readonly string $status,
        public readonly ?string $reason = null,
    ) {
    }

    /** the first 12 characters, enough to tell two versions apart */
    public function shortDigest(): string
    {
        return substr(str_replace('sha256:', '', $this->digest), 0, 12);
    }
}
