<?php

declare(strict_types=1);

namespace App\Plan\Activity;

/**
 * What a container is doing right now, as far as it can be told.
 */
final class ActivityReport
{
    /**
     * @param string[] $lines human-readable things that are running (e.g. workflow names)
     */
    public function __construct(
        /** false = nobody can tell (no access set up): never treated as "idle" or "busy" */
        public readonly bool $known,
        public readonly bool $busy,
        public readonly array $lines = [],
        public readonly ?string $note = null,
    ) {
    }

    public static function unknown(string $note): self
    {
        return new self(false, false, [], $note);
    }
}
