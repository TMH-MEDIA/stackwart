<?php

declare(strict_types=1);

namespace App\Status;

use App\Check\CheckReport;
use App\Compose\ComposePlan;
use App\Docker\DockerDesktopStatus;
use App\Storage\Database;

final class StatusRepository
{
    public function __construct(
        private readonly Database $db,
    ) {
    }

    /**
     * @param ContainerStatus[] $statuses
     */
    public function saveContainers(array $statuses, ?int $now = null): void
    {
        $this->save('containers', array_map(static fn (ContainerStatus $s) => $s->toArray(), $statuses), $now);
    }

    /**
     * @return array{checkedAt: int, statuses: ContainerStatus[]}|null null if nothing was ever checked
     */
    public function loadContainers(): ?array
    {
        $row = $this->load('containers');
        if ($row === null) {
            return null;
        }

        return [
            'checkedAt' => $row['checkedAt'],
            'statuses' => array_map(ContainerStatus::fromArray(...), $row['data']),
        ];
    }

    public function saveDockerDesktop(DockerDesktopStatus $status, ?int $now = null): void
    {
        $this->save('docker_desktop', $status->toArray(), $now);
    }

    /**
     * @return array{checkedAt: int, status: DockerDesktopStatus}|null
     */
    public function loadDockerDesktop(): ?array
    {
        $row = $this->load('docker_desktop');

        return $row === null ? null : ['checkedAt' => $row['checkedAt'], 'status' => DockerDesktopStatus::fromArray($row['data'])];
    }

    /**
     * What it would take to update the compose-managed containers (computed at check time).
     *
     * @param array<string, ComposePlan> $plans container name => plan
     */
    public function saveComposePlans(array $plans, ?int $now = null): void
    {
        $this->save('compose_plans', array_map(static fn (ComposePlan $p) => $p->toArray(), $plans), $now);
    }

    /**
     * @return array<string, ComposePlan>
     */
    public function loadComposePlans(): array
    {
        $row = $this->load('compose_plans');

        return $row === null ? [] : array_map(ComposePlan::fromArray(...), $row['data']);
    }

    /**
     * What the last registry check said about the installed Ollama models.
     *
     * @param array<string, array{remoteDigest: ?string, error: ?string}> $models by name:tag
     */
    public function saveOllamaModels(array $models, ?int $now = null): void
    {
        $this->save('ollama_models', $models, $now);
    }

    /**
     * @return array{checkedAt: int, models: array<string, array{remoteDigest: ?string, error: ?string}>}|null null if never checked
     */
    public function loadOllamaModels(): ?array
    {
        $row = $this->load('ollama_models');

        return $row === null ? null : ['checkedAt' => $row['checkedAt'], 'models' => $row['data']];
    }

    /**
     * The result of the last system check.
     */
    public function saveSystemCheck(CheckReport $report, ?int $now = null): void
    {
        $this->save('system_check', $report->toArray(), $now);
    }

    public function loadSystemCheck(): ?CheckReport
    {
        $row = $this->load('system_check');

        return $row === null ? null : CheckReport::fromArray($row['data']);
    }

    /**
     * @param array<mixed> $data
     */
    private function save(string $key, array $data, ?int $now): void
    {
        $stmt = $this->db->pdo->prepare(
            'INSERT INTO status_cache (key, json, checked_at) VALUES (:key, :json, :at) '
            . 'ON CONFLICT(key) DO UPDATE SET json = excluded.json, checked_at = excluded.checked_at',
        );
        $stmt->execute(['key' => $key, 'json' => json_encode($data, JSON_THROW_ON_ERROR), 'at' => $now ?? time()]);
    }

    /**
     * @return array{checkedAt: int, data: array<mixed>}|null
     */
    private function load(string $key): ?array
    {
        $stmt = $this->db->pdo->prepare('SELECT json, checked_at FROM status_cache WHERE key = :key');
        $stmt->execute(['key' => $key]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : ['checkedAt' => (int) $row['checked_at'], 'data' => json_decode($row['json'], true, flags: JSON_THROW_ON_ERROR)];
    }
}
