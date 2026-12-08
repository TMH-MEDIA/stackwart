<?php

declare(strict_types=1);

namespace App\Dashboard;

/**
 * Small text helpers for what the dashboard shows.
 */
final class Format
{
    public static function bytes(int $bytes): string
    {
        return match (true) {
            $bytes >= 1024 ** 3 => number_format($bytes / 1024 ** 3, 1, ',', '.') . ' GB',
            $bytes >= 1024 ** 2 => number_format($bytes / 1024 ** 2, 0, ',', '.') . ' MB',
            default => number_format($bytes / 1024, 0, ',', '.') . ' KB',
        };
    }

    /**
     * "2026-09-12T10:11:12.123456789+02:00" (Ollama) as "12.09.2026" in the page's timezone.
     */
    public static function isoDate(string $iso, string $timezone = 'Europe/Berlin'): string
    {
        if ($iso === '') {
            return '-';
        }

        // PHP reads at most microseconds, Ollama sends nanoseconds
        $iso = (string) preg_replace('/(\.\d{6})\d+/', '$1', $iso);
        try {
            return (new \DateTimeImmutable($iso))->setTimezone(new \DateTimeZone($timezone))->format('d.m.Y');
        } catch (\Exception) {
            return '-';
        }
    }
}
