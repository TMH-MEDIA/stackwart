<?php

declare(strict_types=1);

namespace App\Tests\Plan;

use App\Plan\Activity\CpuActivityProvider;
use App\Plan\Activity\N8nActivityProvider;
use PHPUnit\Framework\TestCase;

final class ActivityTest extends TestCase
{
    public function testN8nListsRunningAndWaitingExecutionsWithWorkflowNames(): void
    {
        $started = gmdate('Y-m-d\TH:i:s.000\Z', time() - 12 * 60);
        $responses = [
            '/api/v1/executions?status=running&limit=100' => json_encode(['data' => [['id' => 7, 'workflowId' => 'wf1', 'startedAt' => $started]]]),
            '/api/v1/executions?status=waiting&limit=100' => json_encode(['data' => [['id' => 8, 'workflowId' => 'wf2', 'startedAt' => $started]]]),
            '/api/v1/workflows/wf1' => json_encode(['id' => 'wf1', 'name' => 'Support bot']),
            '/api/v1/workflows/wf2' => json_encode(['id' => 'wf2', 'name' => 'Nightly sync']),
        ];

        $report = (new N8nActivityProvider(static fn (string $path) => $responses[$path] ?? throw new \RuntimeException("unexpected {$path}")))->describe();

        self::assertTrue($report->known);
        self::assertTrue($report->busy);
        self::assertSame(['Support bot (seit 12 Min.)', 'Nightly sync (seit 12 Min.)'], $report->lines);
    }

    public function testN8nWithNothingRunningIsKnownAndIdle(): void
    {
        $report = (new N8nActivityProvider(static fn (string $path) => json_encode(['data' => []])))->describe();

        self::assertTrue($report->known);
        self::assertFalse($report->busy);
        self::assertSame([], $report->lines);
    }

    public function testN8nWorkflowNameFallsBackToItsIdWhenTheNameCannotBeRead(): void
    {
        $report = (new N8nActivityProvider(static function (string $path): string {
            if (str_contains($path, 'status=running')) {
                return json_encode(['data' => [['id' => 1, 'workflowId' => 'abc', 'startedAt' => null]]]);
            }
            if (str_contains($path, 'status=waiting')) {
                return json_encode(['data' => []]);
            }
            throw new \RuntimeException('nope');
        }))->describe();

        self::assertSame(['Workflow abc'], $report->lines);
    }

    public function testN8nBeingUnreachableIsUnknownNeverIdle(): void
    {
        // "can't tell" must not look like "nothing running" - that would let a
        // wait-until-idle run start while workflows are active
        $report = (new N8nActivityProvider(static fn (string $path) => throw new \RuntimeException('n8n hat den API-Key abgelehnt')))->describe();

        self::assertFalse($report->known);
        self::assertFalse($report->busy);
        self::assertStringContainsString('API-Key abgelehnt', (string) $report->note);
    }

    public function testCpuPercentFromTwoDockerSamples(): void
    {
        $stats = [
            'cpu_stats' => ['cpu_usage' => ['total_usage' => 600], 'system_cpu_usage' => 10_000, 'online_cpus' => 4],
            'precpu_stats' => ['cpu_usage' => ['total_usage' => 200], 'system_cpu_usage' => 9_000],
        ];

        // 400 / 1000 * 4 cpus * 100
        self::assertEqualsWithDelta(160.0, CpuActivityProvider::cpuPercent($stats), 0.001);
    }

    public function testCpuPercentIsNullWhenDockerHasNoPreviousSampleYet(): void
    {
        self::assertNull(CpuActivityProvider::cpuPercent(['cpu_stats' => ['cpu_usage' => ['total_usage' => 5], 'system_cpu_usage' => 10], 'precpu_stats' => []]));
        self::assertNull(CpuActivityProvider::cpuPercent([]));
    }
}
