<?php

declare(strict_types=1);

namespace App\Plan;

use App\Storage\Database;

/**
 * How long each container was actually away during earlier updates, so the
 * plan can say "about 2 minutes" from experience instead of guessing.
 */
final class TimingRepository
{
    public const DEFAULT_SECONDS = 90;
    private const KEEP = 5;

    public function __construct(private readonly Database $db)
    {
    }

    public function record(string $container, int $seconds, ?int $at = null): void
    {
        $stmt = $this->db->pdo->prepare('INSERT INTO update_timings (container, seconds, at) VALUES (:c, :s, :at)');
        $stmt->execute(['c' => $container, 's' => max(1, $seconds), 'at' => $at ?? time()]);
    }

    /**
     * Median of the last few runs, rounded up to 10 s.
     *
     * @return array{seconds: int, measured: bool}
     */
    public function estimate(string $container): array
    {
        $stmt = $this->db->pdo->prepare('SELECT seconds FROM update_timings WHERE container = :c ORDER BY at DESC, id DESC LIMIT ' . self::KEEP);
        $stmt->execute(['c' => $container]);
        $values = array_map('intval', $stmt->fetchAll(\PDO::FETCH_COLUMN));

        if ($values === []) {
            return ['seconds' => self::DEFAULT_SECONDS, 'measured' => false];
        }

        sort($values);
        $median = $values[intdiv(count($values), 2)];

        return ['seconds' => (int) (ceil($median / 10) * 10), 'measured' => true];
    }
}
