<?php

declare(strict_types=1);

namespace App\Update;

/**
 * State of the update run started from the dashboard, kept as a small JSON
 * file so the page (a separate, short-lived request) can show progress while
 * a background process does the work. Only the latest run is kept.
 *
 * Job shape: id, startedAt, finishedAt, status (running|finished), pid, and
 * items[] of {name, state: pending|running|updated|rolled_back|skipped|failed, message}.
 */
final class UpdateJobStore
{
    /** a run that claims to be running for longer than this is considered dead */
    private const MAX_RUNTIME_SECONDS = 6 * 3600;

    public function __construct(
        private readonly string $dir = '/data/jobs',
    ) {
    }

    /**
     * @return array<string, mixed>|null a run whose process died is reported as "interrupted"
     */
    public function latest(): ?array
    {
        $file = $this->file();
        if (!is_file($file)) {
            return null;
        }

        $job = json_decode((string) file_get_contents($file), true);
        if (!is_array($job)) {
            return null;
        }

        if ($job['status'] === 'running' && !$this->processAlive($job)) {
            $job['status'] = 'interrupted';
        }

        return $job;
    }

    public function isRunning(): bool
    {
        return ($this->latest()['status'] ?? null) === 'running';
    }

    /**
     * @param string[] $names
     * @return array<string, mixed>
     * @throws UpdateException if another run is still going
     */
    public function create(array $names): array
    {
        if ($this->isRunning()) {
            throw new UpdateException('Es läuft bereits ein Update-Lauf - bitte warten, bis er fertig ist.');
        }

        $job = [
            'id' => bin2hex(random_bytes(6)),
            'startedAt' => time(),
            'finishedAt' => null,
            'status' => 'running',
            'pid' => 0,
            'items' => array_map(static fn (string $n) => ['name' => $n, 'state' => 'pending', 'message' => ''], array_values($names)),
        ];
        $this->save($job);

        return $job;
    }

    /**
     * @param array<string, mixed> $job
     */
    public function save(array $job): void
    {
        if (!is_dir($this->dir) && !mkdir($this->dir, 0777, true) && !is_dir($this->dir)) {
            throw new UpdateException("cannot create job directory {$this->dir}");
        }

        $tmp = $this->file() . '.tmp';
        file_put_contents($tmp, json_encode($job, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        rename($tmp, $this->file());
    }

    public function dismiss(): void
    {
        if ($this->isRunning()) {
            throw new UpdateException('Der Update-Lauf ist noch nicht fertig.');
        }
        if (is_file($this->file())) {
            unlink($this->file());
        }
    }

    private function file(): string
    {
        return rtrim($this->dir, '/') . '/latest.json';
    }

    /**
     * @param array<string, mixed> $job
     */
    private function processAlive(array $job): bool
    {
        if (time() - (int) $job['startedAt'] > self::MAX_RUNTIME_SECONDS) {
            return false;
        }

        $pid = (int) $job['pid'];
        if ($pid === 0) {
            return time() - (int) $job['startedAt'] < 60; // still starting up
        }

        return is_dir('/proc/' . $pid) || !is_dir('/proc'); // no /proc (not Linux): assume alive
    }
}
