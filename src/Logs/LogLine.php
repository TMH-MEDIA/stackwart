<?php

declare(strict_types=1);

namespace App\Logs;

/**
 * One line of a container log: when Docker received it (unix time, null if unknown), the text, how serious it looks.
 */
final class LogLine
{
    public const INFO = 'info';
    public const WARN = 'warn';
    public const ERROR = 'error';

    public function __construct(
        public readonly ?int $time,
        public readonly string $text,
        public readonly string $level = self::INFO,
    ) {
    }

    public function isProblem(): bool
    {
        return $this->level !== self::INFO;
    }

    /** the time in the zone shown to the user, e.g. "30.10.2026 11:04:05" */
    public function timeIn(string $timezone = 'Europe/Berlin'): string
    {
        if ($this->time === null) {
            return '';
        }

        return (new \DateTimeImmutable('@' . $this->time))->setTimezone(new \DateTimeZone($timezone))->format('d.m.Y H:i:s');
    }
}
