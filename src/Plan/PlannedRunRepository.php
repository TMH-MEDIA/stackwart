<?php

declare(strict_types=1);

namespace App\Plan;

use App\Storage\Database;

final class PlannedRunRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Only one ordered run exists at a time; a new order replaces the old one.
     *
     * @param string[] $names
     */
    public function create(array $names, int $startAt, bool $waitForIdle, int $deadlineAt): PlannedRun
    {
        $this->db->pdo->exec("UPDATE planned_run SET status = '" . PlannedRun::CANCELLED . "' WHERE status = '" . PlannedRun::PENDING . "'");

        $stmt = $this->db->pdo->prepare(
            'INSERT INTO planned_run (names_json, start_at, wait_idle, deadline_at, created_at, status) VALUES (:n, :s, :w, :d, :c, :st)',
        );
        $stmt->execute([
            'n' => json_encode(array_values($names), JSON_THROW_ON_ERROR),
            's' => $startAt,
            'w' => $waitForIdle ? 1 : 0,
            'd' => $deadlineAt,
            'c' => time(),
            'st' => PlannedRun::PENDING,
        ]);

        return $this->pending() ?? throw new \RuntimeException('planned run was not stored');
    }

    public function pending(): ?PlannedRun
    {
        $row = $this->db->pdo->query("SELECT * FROM planned_run WHERE status = '" . PlannedRun::PENDING . "' ORDER BY id DESC LIMIT 1")->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : new PlannedRun(
            (int) $row['id'],
            json_decode((string) $row['names_json'], true, flags: JSON_THROW_ON_ERROR),
            (int) $row['start_at'],
            (bool) $row['wait_idle'],
            (int) $row['deadline_at'],
            (string) $row['status'],
        );
    }

    public function setStatus(int $id, string $status): void
    {
        $stmt = $this->db->pdo->prepare('UPDATE planned_run SET status = :s WHERE id = :id');
        $stmt->execute(['s' => $status, 'id' => $id]);
    }

    public function cancelPending(): void
    {
        $this->db->pdo->exec("UPDATE planned_run SET status = '" . PlannedRun::CANCELLED . "' WHERE status = '" . PlannedRun::PENDING . "'");
    }
}
