<?php

declare(strict_types=1);

namespace App\Task;

use App\Update\UpdateException;

/**
 * State of a background task (see TaskKind), kept as a small JSON file per
 * kind so the dashboard - a separate, short-lived request - can show progress
 * while another process does the work. Same idea as UpdateJobStore, which does
 * this for update runs. Only the latest task of each kind is kept.
 *
 * Task shape: id, kind, startedAt, finishedAt, status
 * (running|finished|failed|interrupted), pid, summary (result text), error,
 * items[] of {name, state: pending|running|done|failed|skipped, message}, args (input of the task).
 */
final class TaskStore
{
    /** a task that claims to be running for longer than this is considered dead (a huge Ollama model can take hours) */
    private const MAX_RUNTIME_SECONDS = 12 * 3600;

    public function __construct(
        private readonly string $dir = '/data/tasks',
    ) {
    }

    /**
     * @return array<string, mixed>|null a task whose process died is reported as "interrupted"
     */
    public function latest(string $kind): ?array
    {
        $file = $this->file($kind);
        if (!is_file($file)) {
            return null;
        }

        $task = json_decode((string) file_get_contents($file), true);
        if (!is_array($task) || !isset($task['status'])) {
            return null;
        }

        if ($task['status'] === 'running' && !$this->processAlive($task)) {
            $task['status'] = 'interrupted';
        }

        return $task;
    }

    public function isRunning(string $kind): bool
    {
        return ($this->latest($kind)['status'] ?? null) === 'running';
    }

    /**
     * @param string[] $itemNames
     * @param array<string, mixed> $args what the task is to do (e.g. the models to download), read by its handler
     * @return array<string, mixed>
     * @throws UpdateException if a task of this kind is still going
     */
    public function create(string $kind, array $itemNames = [], array $args = []): array
    {
        $this->ensureDir();

        // two clicks at the same moment must not start two tasks
        $lock = fopen($this->dir . '/' . $kind . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new UpdateException("cannot lock task directory {$this->dir}");
        }

        try {
            if ($this->isRunning($kind)) {
                throw new UpdateException('Dieser Vorgang läuft bereits - bitte warten, bis er fertig ist.');
            }

            $task = [
                'id' => bin2hex(random_bytes(6)),
                'kind' => $kind,
                'startedAt' => time(),
                'finishedAt' => null,
                'status' => 'running',
                'pid' => 0,
                'summary' => null,
                'error' => null,
                'args' => $args,
                'items' => array_map(
                    static fn (string $n): array => ['name' => $n, 'state' => 'pending', 'message' => ''],
                    array_values($itemNames),
                ),
            ];
            $this->save($task);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return $task;
    }

    /**
     * @param array<string, mixed> $task
     */
    public function save(array $task): void
    {
        $this->ensureDir();

        $file = $this->file((string) $task['kind']);
        $tmp = $file . '.tmp';
        file_put_contents($tmp, json_encode($task, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        rename($tmp, $file);
    }

    public function dismiss(string $kind): void
    {
        if ($this->isRunning($kind)) {
            throw new UpdateException('Der Vorgang ist noch nicht fertig.');
        }
        if (is_file($this->file($kind))) {
            unlink($this->file($kind));
        }
    }

    private function file(string $kind): string
    {
        if (!TaskKind::isValid($kind)) {
            throw new \InvalidArgumentException("unknown task kind \"{$kind}\"");
        }

        return rtrim($this->dir, '/') . '/' . $kind . '.json';
    }

    private function ensureDir(): void
    {
        if (!is_dir($this->dir) && !mkdir($this->dir, 0777, true) && !is_dir($this->dir)) {
            throw new UpdateException("cannot create task directory {$this->dir}");
        }
    }

    /**
     * @param array<string, mixed> $task
     */
    private function processAlive(array $task): bool
    {
        if (time() - (int) $task['startedAt'] > self::MAX_RUNTIME_SECONDS) {
            return false;
        }

        $pid = (int) ($task['pid'] ?? 0);
        if ($pid === 0) {
            return time() - (int) $task['startedAt'] < 60; // still starting up
        }

        return is_dir('/proc/' . $pid) || !is_dir('/proc'); // no /proc (not Linux): assume alive
    }
}
