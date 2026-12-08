<?php

declare(strict_types=1);

namespace App\Storage;

final class Database
{
    public readonly \PDO $pdo;

    public function __construct(string $path)
    {
        $dir = dirname($path);
        if ($path !== ':memory:' && !is_dir($dir)) {
            mkdir($dir, recursive: true);
        }

        $this->pdo = new \PDO('sqlite:' . $path);
        $this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('PRAGMA foreign_keys = ON');

        $this->migrate();
    }

    private function migrate(): void
    {
        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS backups (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                container_name TEXT NOT NULL,
                started_at TEXT NOT NULL,
                finished_at TEXT,
                status TEXT NOT NULL DEFAULT 'running',
                backup_dir TEXT NOT NULL,
                snapshots_json TEXT,
                error_message TEXT
            )
            SQL);

        $this->pdo->exec(
            'CREATE INDEX IF NOT EXISTS idx_backups_container_started ON backups (container_name, started_at)',
        );

        // Runtime-editable settings (scheduling interval, notify channels, ...).
        // config.yaml stays the read-only source of DEFAULTS (it's meant to be
        // mounted `:ro` per the brief) - a row here overrides its default.
        // Never store a resolved secret value: notify channel tokens are
        // stored as an env-var NAME (token_env), read from the environment
        // at send time, same as config.yaml's own ${VAR} convention.
        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS settings (
                key TEXT PRIMARY KEY,
                value TEXT NOT NULL
            )
            SQL);

        // Last check results (containers, Docker Desktop) as JSON snapshots, so
        // the dashboard shows them instantly and can say when they were taken.
        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS status_cache (
                key TEXT PRIMARY KEY,
                json TEXT NOT NULL,
                checked_at INTEGER NOT NULL
            )
            SQL);

        // How long each container was away in earlier updates (for the plan's time estimates).
        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS update_timings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                container TEXT NOT NULL,
                seconds INTEGER NOT NULL,
                at INTEGER NOT NULL
            )
            SQL);

        // An update run ordered for later ("tonight at 3", "when nothing is running").
        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS planned_run (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                names_json TEXT NOT NULL,
                start_at INTEGER NOT NULL,
                wait_idle INTEGER NOT NULL,
                deadline_at INTEGER NOT NULL,
                created_at INTEGER NOT NULL,
                status TEXT NOT NULL
            )
            SQL);

        $this->pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS schedule_state (
                key TEXT PRIMARY KEY,
                last_run_at INTEGER NOT NULL
            )
            SQL);
    }
}
