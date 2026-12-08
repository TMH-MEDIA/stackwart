<?php

declare(strict_types=1);

namespace App\Update;

/**
 * The stations an update passes through and how far along a running run is.
 *
 * The runner only reports WHICH station a container is at (and when it got
 * there); how much of the bar that means is worked out here, when the page is
 * drawn. A station's share of the bar is a rough guess - the point is a bar that
 * moves forward and never back, not an exact forecast. Downloading and backing
 * up have no known length, so they count only once finished; the waiting time
 * at the end ("stays up for 30 seconds") is the one part that is measured.
 */
final class UpdateSteps
{
    public const BACKUP = 'backup';
    public const PULL = 'pull';
    public const SWAP = 'swap';
    public const VERIFY = 'verify';

    /** seconds the last station is expected to take (stability window plus the first start) */
    public const VERIFY_EXPECTED_SECONDS = 45;

    /** used for the overall bar when nothing is known about a container yet */
    public const DEFAULT_WEIGHT = 90;

    /** @var array<string, array{label: string, base: float, share: float}> */
    private const STEPS = [
        self::BACKUP => ['label' => 'Sicherung anlegen', 'base' => 0.00, 'share' => 0.25],
        self::PULL => ['label' => 'Neue Version laden', 'base' => 0.25, 'share' => 0.35],
        self::SWAP => ['label' => 'Dienst ersetzen', 'base' => 0.60, 'share' => 0.10],
        self::VERIFY => ['label' => 'Prüfen, ob er stabil läuft', 'base' => 0.70, 'share' => 0.30],
    ];

    public static function isKnown(string $step): bool
    {
        return isset(self::STEPS[$step]);
    }

    public static function label(?string $step): string
    {
        return $step !== null && isset(self::STEPS[$step]) ? self::STEPS[$step]['label'] : 'Wird vorbereitet';
    }

    /**
     * What the bar shows when a container reaches a station - never less than it showed before.
     *
     * @param array<string, mixed> $item
     */
    public static function baseAfterReaching(array $item, string $step): float
    {
        return max((float) ($item['base'] ?? 0.0), self::STEPS[$step]['base'] ?? 0.0);
    }

    /**
     * How far one container of the run is, 0.0 to 1.0.
     *
     * @param array<string, mixed> $item
     */
    public static function fraction(array $item, int $now): float
    {
        return match ($item['state'] ?? 'pending') {
            'pending' => 0.0,
            'running' => self::running($item, $now),
            default => 1.0, // updated, rolled back, skipped, failed: this one is over
        };
    }

    /**
     * The whole queue as one number, 0.0 to 1.0: containers that take longer
     * (by what earlier runs measured) weigh more.
     *
     * @param array<string, mixed> $job
     */
    public static function overall(array $job, int $now): float
    {
        $total = 0.0;
        $done = 0.0;
        foreach ($job['items'] ?? [] as $item) {
            $weight = max(1, (int) ($item['weight'] ?? self::DEFAULT_WEIGHT));
            $total += $weight;
            $done += $weight * self::fraction($item, $now);
        }

        return $total > 0 ? $done / $total : 0.0;
    }

    /**
     * Rough seconds until the queue is through, from the same weights; null while it cannot be said.
     *
     * @param array<string, mixed> $job
     */
    public static function remainingSeconds(array $job, int $now): ?int
    {
        $left = 0.0;
        foreach ($job['items'] ?? [] as $item) {
            $left += max(1, (int) ($item['weight'] ?? self::DEFAULT_WEIGHT)) * (1 - self::fraction($item, $now));
        }

        return (int) round($left);
    }

    /**
     * @param array<string, mixed> $item
     */
    private static function running(array $item, int $now): float
    {
        $step = (string) ($item['step'] ?? '');
        $base = (float) ($item['base'] ?? 0.0);
        if (!self::isKnown($step)) {
            return $base;
        }

        $inside = 0.0;
        if ($step === self::VERIFY) {
            $elapsed = max(0, $now - (int) ($item['stepAt'] ?? $now));
            $inside = self::STEPS[self::VERIFY]['share'] * min(1.0, $elapsed / self::VERIFY_EXPECTED_SECONDS);
        }

        return min(0.99, $base + $inside); // 100 % only when the container really is done
    }
}
