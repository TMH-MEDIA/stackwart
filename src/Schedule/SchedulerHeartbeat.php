<?php

declare(strict_types=1);

namespace App\Schedule;

use App\Storage\Database;

/**
 * A sign of life of the scheduler: it writes the time into the database on every pass (about once a
 * minute), so the system check and the dashboard can tell "runs" from "stands still".
 */
final class SchedulerHeartbeat
{
    private const KEY = 'heartbeat';

    public static function record(Database $db, int $now): void
    {
        $stmt = $db->pdo->prepare(
            'INSERT INTO schedule_state (key, last_run_at) VALUES (:key, :ts) '
            . 'ON CONFLICT(key) DO UPDATE SET last_run_at = excluded.last_run_at',
        );
        $stmt->execute(['key' => self::KEY, 'ts' => $now]);
    }

    /** @return int|null unix time of the last pass, null if the scheduler never ran */
    public static function lastAt(Database $db): ?int
    {
        $stmt = $db->pdo->prepare('SELECT last_run_at FROM schedule_state WHERE key = :key');
        $stmt->execute(['key' => self::KEY]);
        $value = $stmt->fetchColumn();

        return $value === false ? null : (int) $value;
    }
}
