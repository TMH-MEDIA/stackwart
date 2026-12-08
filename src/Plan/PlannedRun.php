<?php

declare(strict_types=1);

namespace App\Plan;

/**
 * An update run the user has ordered for later ("tonight at 3", "when nothing
 * is running"). The scheduler starts it when it is due.
 */
final class PlannedRun
{
    public const PENDING = 'pending';
    public const STARTED = 'started';
    public const CANCELLED = 'cancelled';
    public const EXPIRED = 'expired';

    /**
     * @param string[] $names containers to update
     */
    public function __construct(
        public readonly int $id,
        public readonly array $names,
        public readonly int $startAt,
        /** only start once none of the containers shows activity */
        public readonly bool $waitForIdle,
        /** with waitForIdle: give up (and say so) after this time instead of waiting forever */
        public readonly int $deadlineAt,
        public readonly string $status,
    ) {
    }
}
