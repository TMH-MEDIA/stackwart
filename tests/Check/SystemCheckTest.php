<?php

declare(strict_types=1);

namespace App\Tests\Check;

use App\Check\CheckContext;
use App\Check\CheckItem;
use App\Check\CheckReport;
use App\Check\Probes;
use App\Check\SystemCheck;
use PHPUnit\Framework\TestCase;

/**
 * The run of the check with fake measurements: no Docker, no network, no files.
 */
final class SystemCheckTest extends TestCase
{
    public const NOW = 1_800_000_000;

    /**
     * @param array<string, mixed> $values
     */
    private function probes(array $values = []): Probes
    {
        return new class ($values) implements Probes {
            /** @var string[] */
            public array $calls = [];

            /** @param array<string, mixed> $v */
            public function __construct(private array $v)
            {
            }

            private function value(string $key, mixed $default): mixed
            {
                $this->calls[] = $key;
                $v = $this->v[$key] ?? $default;
                if ($v instanceof \Throwable) {
                    throw $v;
                }

                return $v;
            }

            public function docker(): array
            {
                return $this->value('docker', ['version' => ['Version' => '27.0', 'ApiVersion' => '1.46', 'Platform' => ['Name' => 'Docker Engine']], 'containers' => 3]);
            }

            public function writeTest(string $dir): array
            {
                return $this->value('write:' . $dir, ['exists' => true, 'writable' => true, 'error' => null]);
            }

            public function disk(string $dir): array
            {
                return $this->value('disk:' . $dir, ['free' => 80 * 1024 ** 3, 'total' => 200 * 1024 ** 3]);
            }

            public function file(string $path): array
            {
                return $this->value('file:' . $path, ['exists' => true, 'readable' => true, 'writable' => true]);
            }

            public function dns(string $host): bool
            {
                return $this->value('dns:' . $host, true);
            }

            public function head(string $url, int $timeoutSeconds): array
            {
                return $this->value('head:' . $url, ['status' => 401, 'ms' => 100, 'date' => SystemCheckTest::NOW, 'error' => null]);
            }

            public function tlsDownload(): array
            {
                return $this->value('tls', ['bytes' => 12_000_000, 'seconds' => 3.0, 'image' => 'python:3-alpine']);
            }

            public function ollamaVersion(string $host): string
            {
                return $this->value('ollama', '0.5.1');
            }

            public function n8nWorkflows(string $url): int
            {
                return $this->value('n8n', 4);
            }

            public function tool(): array
            {
                return $this->value('tool', ['version' => '1.0', 'commit' => null, 'php' => '8.3.0', 'missing_extensions' => [], 'missing_tables' => [], 'database_ok' => true, 'heartbeat' => SystemCheckTest::NOW - 20]);
            }
        };
    }

    private function check(Probes $probes, ?CheckContext $context = null, bool $proxy = false, ?\Closure $progress = null): CheckReport
    {
        return (new SystemCheck($probes, $context ?? new CheckContext(), static fn (): int => self::NOW, $proxy))->run($progress);
    }

    private function item(CheckReport $report, string $id): CheckItem
    {
        foreach ($report->items as $item) {
            if ($item->id === $id) {
                return $item;
            }
        }
        self::fail("no item {$id}");
    }

    public function testAHealthySystemGivesAllClear(): void
    {
        $report = $this->check($this->probes());

        self::assertSame('Alles in Ordnung', $report->verdict());
        self::assertSame([], $report->problems());
        self::assertSame(self::NOW, $report->finishedAt);
        self::assertEqualsCanonicalizing(array_keys(SystemCheck::STEP_OF), array_map(static fn (CheckItem $i): string => $i->id, $report->items), 'every item belongs to a step');
    }

    public function testEveryItemIsAssignedToAKnownStep(): void
    {
        foreach (SystemCheck::STEP_OF as $itemId => $stepId) {
            self::assertArrayHasKey($stepId, SystemCheck::STEPS, $itemId);
        }
    }

    public function testNotConfiguredServicesAreSkippedAndNeverContacted(): void
    {
        $probes = $this->probes();

        $report = $this->check($probes);

        self::assertSame(CheckItem::SKIPPED, $this->item($report, 'ollama')->status);
        self::assertSame(CheckItem::SKIPPED, $this->item($report, 'n8n')->status);
        self::assertSame(CheckItem::SKIPPED, $this->item($report, 'ntfy')->status);
        self::assertNotContains('ollama', $probes->calls);
        self::assertNotContains('n8n', $probes->calls);
    }

    public function testConfiguredServicesAreAskedAndTheirFailuresStayWarnings(): void
    {
        $context = new CheckContext(ollamaHost: 'http://ollama.test:11434', n8nUrl: 'http://n8n.test', n8nKeySet: true, ntfyUrls: ['http://ntfy-a.test/t', 'http://ntfy-b.test/t']);
        $probes = $this->probes([
            'ollama' => new \RuntimeException('Ollama nicht erreichbar'),
            'n8n' => new \RuntimeException('n8n hat den API-Key abgelehnt'),
            'head:http://ntfy-b.test/t' => ['status' => null, 'ms' => 5000, 'date' => null, 'error' => 'timeout'],
        ]);

        $report = $this->check($probes, $context);

        self::assertSame(CheckItem::WARN, $this->item($report, 'ollama')->status);
        self::assertSame(CheckItem::WARN, $this->item($report, 'n8n')->status);
        self::assertSame('nicht erreichbar: Kanal 2', $this->item($report, 'ntfy')->summary);
        self::assertSame(0, $report->errorCount());
        self::assertSame('3 Hinweise (3 Warnungen)', $report->verdict());
        foreach ($report->items as $item) {
            self::assertStringNotContainsString('ntfy-a.test', $item->summary . $item->explanation . $item->remedy, 'configured addresses are never repeated');
            self::assertStringNotContainsString('ntfy-b.test', $item->summary . $item->explanation . $item->remedy);
        }
    }

    public function testAnN8nAddressWithoutKeyIsNotContacted(): void
    {
        $probes = $this->probes();

        $report = $this->check($probes, new CheckContext(n8nUrl: 'http://n8n.test', n8nKeySet: false));

        self::assertSame(CheckItem::WARN, $this->item($report, 'n8n')->status);
        self::assertNotContains('n8n', $probes->calls);
    }

    public function testAFailingStepIsReportedAndDoesNotHideTheOthers(): void
    {
        $probes = $this->probes(['disk:/data' => new \LogicException('boom')]);

        $report = $this->check($probes);

        // the "files" step broke: one error for it ...
        $broken = array_values(array_filter($report->items, static fn (CheckItem $i): bool => str_contains($i->summary, 'abgebrochen')));
        self::assertCount(1, $broken);
        self::assertSame(CheckItem::ERROR, $broken[0]->status);
        self::assertStringContainsString('boom', $broken[0]->summary);
        // ... and the later steps still ran
        self::assertSame(CheckItem::OK, $this->item($report, 'tls_download')->status);
        self::assertSame(CheckItem::OK, $this->item($report, 'tool_database')->status);
    }

    public function testDockerAndDownloadFailuresAreErrors(): void
    {
        $report = $this->check($this->probes([
            'docker' => new \RuntimeException('Docker API request failed: no such file'),
            'tls' => new \RuntimeException('tls: bad record MAC'),
        ]));

        self::assertSame(CheckItem::ERROR, $this->item($report, 'docker')->status);
        self::assertSame(CheckItem::ERROR, $this->item($report, 'tls_download')->status);
        self::assertStringContainsString('bad record MAC', $this->item($report, 'tls_download')->explanation);
        self::assertSame(2, $report->errorCount());
    }

    public function testFreeSpaceUsesTheSmallerOfDataAndBackupVolume(): void
    {
        $report = $this->check($this->probes(['disk:/backups' => ['free' => 500 * 1024 ** 2, 'total' => 10 * 1024 ** 3]]));

        self::assertSame(CheckItem::ERROR, $this->item($report, 'disk')->status);
    }

    public function testClockSkewIsTheMedianOfTheRegistryDates(): void
    {
        $head = static fn (?int $date): array => ['status' => 200, 'ms' => 50, 'date' => $date, 'error' => null];
        // three registries agree, one is off: the median ignores the outlier
        $report = $this->check($this->probes([
            'head:https://registry-1.docker.io/v2/' => $head(self::NOW + 1),
            'head:https://ghcr.io/v2/' => $head(self::NOW),
            'head:https://mcr.microsoft.com/v2/' => $head(self::NOW + 3600),
            'head:https://registry.ollama.ai/v2/' => $head(self::NOW - 1),
        ]));

        self::assertSame(CheckItem::OK, $this->item($report, 'clock')->status);
    }

    public function testAWrongClockIsFoundWhenAllRegistriesDisagreeWithIt(): void
    {
        $head = ['status' => 200, 'ms' => 50, 'date' => self::NOW + 400, 'error' => null];
        $values = [];
        foreach (array_keys(SystemCheck::REGISTRIES) as $host) {
            $values["head:https://{$host}/v2/"] = $head;
        }

        $report = $this->check($this->probes($values));

        self::assertSame(CheckItem::WARN, $this->item($report, 'clock')->status);
        self::assertStringContainsString('geht nach', $this->item($report, 'clock')->summary);
    }

    public function testNoRegistryAnswersMeansNoClockCheckAndAnError(): void
    {
        $down = ['status' => null, 'ms' => 6000, 'date' => null, 'error' => 'unreachable'];
        $values = [];
        foreach (array_keys(SystemCheck::REGISTRIES) as $host) {
            $values["head:https://{$host}/v2/"] = $down;
            $values["dns:{$host}"] = false;
        }

        $report = $this->check($this->probes($values));

        self::assertSame(CheckItem::ERROR, $this->item($report, 'registries')->status);
        self::assertSame(CheckItem::ERROR, $this->item($report, 'dns')->status);
        self::assertSame(CheckItem::SKIPPED, $this->item($report, 'clock')->status);
    }

    public function testProgressIsReportedBeforeAndAfterEveryStep(): void
    {
        $events = [];

        $this->check($this->probes(), progress: static function (string $id, string $title, ?array $items) use (&$events): void {
            $events[] = $id . ($items === null ? ':start' : ':done(' . count($items) . ')');
        });

        self::assertSame(
            ['docker:start', 'docker:done(1)', 'files:start', 'files:done(4)', 'network:start', 'network:done(3)', 'tls:start', 'tls:done(1)', 'services:start', 'services:done(4)', 'tool:start', 'tool:done(4)'],
            $events,
        );
    }

    public function testTheReportSurvivesStoringAsAnArray(): void
    {
        $report = $this->check($this->probes(['docker' => new \RuntimeException('weg')]));

        $again = CheckReport::fromArray(json_decode(json_encode($report->toArray(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));

        self::assertEquals($report, $again);
    }
}
