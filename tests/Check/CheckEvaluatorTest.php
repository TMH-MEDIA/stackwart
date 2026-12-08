<?php

declare(strict_types=1);

namespace App\Tests\Check;

use App\Check\CheckEvaluator;
use App\Check\CheckItem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The verdicts of the system check: every threshold, from both sides.
 */
final class CheckEvaluatorTest extends TestCase
{
    private const GB = 1024 ** 3;

    public function testDockerErrorExplainsAndNamesTheRemedy(): void
    {
        $item = CheckEvaluator::docker(null, 'Docker API request failed: Could not connect');

        self::assertSame(CheckItem::ERROR, $item->status);
        self::assertStringContainsString('Could not connect', $item->summary);
        self::assertStringContainsString('docker.sock', $item->remedy);
    }

    public function testDockerOkTellsVersionContainersAndDesktop(): void
    {
        $desktop = CheckEvaluator::docker(['version' => ['Version' => '29.0.0', 'ApiVersion' => '1.51', 'Platform' => ['Name' => 'Docker Desktop 4.85.0 (1)']], 'containers' => 7], null);
        $engine = CheckEvaluator::docker(['version' => ['Version' => '27.1.1', 'ApiVersion' => '1.46', 'Platform' => ['Name' => 'Docker Engine - Community']], 'containers' => 0], null);

        self::assertSame(CheckItem::OK, $desktop->status);
        self::assertStringContainsString('Docker 29.0.0 (API 1.51), 7 Container, Docker Desktop: ja', $desktop->summary);
        self::assertStringContainsString('Docker Desktop: nein', $engine->summary);
    }

    public function testWritableFolderStates(): void
    {
        self::assertSame(CheckItem::OK, CheckEvaluator::writable('write_data', 'Datenordner', 'Der Datenordner', ['exists' => true, 'writable' => true, 'error' => null])->status);

        $readOnly = CheckEvaluator::writable('write_data', 'Datenordner', 'Der Datenordner', ['exists' => true, 'writable' => false, 'error' => 'Schreiben schlug fehl']);
        self::assertSame(CheckItem::ERROR, $readOnly->status);
        self::assertStringContainsString('nicht beschreibbar', $readOnly->summary);

        $missing = CheckEvaluator::writable('write_backups', 'Backup-Ordner', 'Der Backup-Ordner', ['exists' => false, 'writable' => false, 'error' => null]);
        self::assertStringContainsString('fehlt', $missing->summary);

        $optional = CheckEvaluator::writable('write_backups', 'Backup-Ordner', 'Der Backup-Ordner', ['exists' => false, 'writable' => false, 'error' => null], required: false);
        self::assertSame(CheckItem::WARN, $optional->status);
    }

    public function testConfigFilesStates(): void
    {
        $good = ['exists' => true, 'readable' => true, 'writable' => true];

        self::assertSame(CheckItem::OK, CheckEvaluator::configFiles($good, $good)->status);
        self::assertSame(CheckItem::ERROR, CheckEvaluator::configFiles(['exists' => false, 'readable' => false, 'writable' => false], $good)->status);
        self::assertSame(CheckItem::ERROR, CheckEvaluator::configFiles(['exists' => true, 'readable' => false, 'writable' => false], $good)->status);
        self::assertSame(CheckItem::WARN, CheckEvaluator::configFiles($good, ['exists' => true, 'readable' => true, 'writable' => false])->status, 'a secrets file that cannot be written is only a warning');
        self::assertSame(CheckItem::WARN, CheckEvaluator::configFiles($good, ['exists' => false, 'readable' => false, 'writable' => false])->status);
    }

    /**
     * @return array<string, array{int, string}>
     */
    public static function diskCases(): array
    {
        return [
            'plenty' => [50 * self::GB, CheckItem::OK],
            'exactly the warning limit' => [5 * self::GB, CheckItem::OK],
            'just below the warning limit' => [5 * self::GB - 1, CheckItem::WARN],
            'exactly the error limit' => [1 * self::GB, CheckItem::WARN],
            'just below the error limit' => [1 * self::GB - 1, CheckItem::ERROR],
            'nothing left' => [0, CheckItem::ERROR],
        ];
    }

    #[DataProvider('diskCases')]
    public function testDiskThresholds(int $free, string $expected): void
    {
        self::assertSame($expected, CheckEvaluator::disk($free, 100 * self::GB)->status);
    }

    public function testDnsPartlyAndCompletelyBroken(): void
    {
        self::assertSame(CheckItem::OK, CheckEvaluator::dns(['a.example' => true, 'b.example' => true])->status);

        $partly = CheckEvaluator::dns(['a.example' => true, 'b.example' => false]);
        self::assertSame(CheckItem::WARN, $partly->status);
        self::assertStringContainsString('b.example', $partly->summary);

        self::assertSame(CheckItem::ERROR, CheckEvaluator::dns(['a.example' => false, 'b.example' => false])->status);
    }

    public function testRegistriesStates(): void
    {
        $fast = ['status' => 401, 'ms' => 120, 'date' => null, 'error' => null];
        $slow = ['status' => 200, 'ms' => 3001, 'date' => null, 'error' => null];
        $down = ['status' => null, 'ms' => 6000, 'date' => null, 'error' => 'Connection timed out'];

        self::assertSame(CheckItem::OK, CheckEvaluator::registries(['a' => $fast, 'b' => $fast], false)->status, '401 is an answer: reachable');
        self::assertSame(CheckItem::WARN, CheckEvaluator::registries(['a' => $fast, 'b' => $slow], false)->status);
        self::assertSame(CheckItem::OK, CheckEvaluator::registries(['a' => $fast, 'b' => ['status' => 200, 'ms' => 3000, 'date' => null, 'error' => null]], false)->status, 'exactly 3 seconds is still fine');
        self::assertSame(CheckItem::WARN, CheckEvaluator::registries(['a' => $fast, 'b' => $down], false)->status);
        self::assertSame(CheckItem::ERROR, CheckEvaluator::registries(['a' => $down, 'b' => $down], false)->status);
    }

    public function testRegistriesMentionAProxyWithoutShowingItsValue(): void
    {
        $down = ['status' => null, 'ms' => 6000, 'date' => null, 'error' => null];

        $item = CheckEvaluator::registries(['a' => $down], true);

        self::assertStringContainsString('Proxy', $item->explanation);
        self::assertStringNotContainsString('://', $item->explanation);
        self::assertStringNotContainsString('Proxy', CheckEvaluator::registries(['a' => $down], false)->explanation);
    }

    public function testTlsDownloadSpeedThreshold(): void
    {
        $fast = CheckEvaluator::tlsDownload(['bytes' => 10_000_000, 'seconds' => 2.0, 'image' => 'x:1'], null);
        $slow = CheckEvaluator::tlsDownload(['bytes' => 10_000_000, 'seconds' => 40.0, 'image' => 'x:1'], null);

        self::assertSame(CheckItem::OK, $fast->status);
        self::assertStringContainsString('5,0 MB/s', $fast->summary);
        self::assertSame(CheckItem::WARN, $slow->status);
        self::assertStringContainsString('0,3 MB/s', $slow->summary);
    }

    public function testTlsFailureOfTheKnownKindPointsToTheReadme(): void
    {
        $known = CheckEvaluator::tlsDownload(null, 'cURL error: tls: bad record MAC');
        $other = CheckEvaluator::tlsDownload(null, 'das Datenpaket wurde mit HTTP 429 abgelehnt');

        self::assertSame(CheckItem::ERROR, $known->status);
        self::assertStringContainsString('bad record MAC', $known->explanation);
        self::assertStringContainsString('README', $known->remedy);
        self::assertStringNotContainsString('bad record MAC', $other->explanation);
        self::assertStringContainsString('HTTP 429', $other->summary);
    }

    public function testServicesThatAreNotSetUpAreSkippedNotFailed(): void
    {
        self::assertSame(CheckItem::SKIPPED, CheckEvaluator::ollama(null, null, false)->status);
        self::assertSame(CheckItem::SKIPPED, CheckEvaluator::n8n(null, null, false, false)->status);
        self::assertSame(CheckItem::SKIPPED, CheckEvaluator::ntfy([])->status);
        self::assertFalse(CheckEvaluator::ollama(null, null, false)->isProblem());
    }

    public function testServiceFailuresAreWarnings(): void
    {
        self::assertSame(CheckItem::WARN, CheckEvaluator::ollama(null, 'timeout', true)->status);
        self::assertSame(CheckItem::OK, CheckEvaluator::ollama('0.5.1', null, true)->status);
        self::assertSame(CheckItem::WARN, CheckEvaluator::n8n(null, null, true, false)->status, 'an address without a key');
        self::assertSame(CheckItem::WARN, CheckEvaluator::n8n(null, 'n8n hat den API-Key abgelehnt', true, true)->status);
        self::assertSame(CheckItem::OK, CheckEvaluator::n8n(12, null, true, true)->status);
        self::assertSame(CheckItem::WARN, CheckEvaluator::hostGateway(false)->status);
        self::assertSame(CheckItem::OK, CheckEvaluator::hostGateway(true)->status);

        $up = ['status' => 200, 'ms' => 10, 'date' => null, 'error' => null];
        $down = ['status' => null, 'ms' => 5000, 'date' => null, 'error' => 'x'];
        self::assertSame(CheckItem::OK, CheckEvaluator::ntfy(['Kanal 1' => $up])->status);
        $item = CheckEvaluator::ntfy(['Kanal 1' => $up, 'Kanal 2' => $down]);
        self::assertSame(CheckItem::WARN, $item->status);
        self::assertSame('nicht erreichbar: Kanal 2', $item->summary, 'channels are named by number: the address is never repeated');
    }

    /**
     * @return array<string, array{?int, string}>
     */
    public static function clockCases(): array
    {
        return [
            'unknown' => [null, CheckItem::SKIPPED],
            'exact' => [0, CheckItem::OK],
            'a minute ahead' => [-60, CheckItem::OK],
            'just below the warning limit' => [119, CheckItem::OK],
            'at the warning limit, behind' => [120, CheckItem::WARN],
            'at the warning limit, ahead' => [-120, CheckItem::WARN],
            'just below the error limit' => [599, CheckItem::WARN],
            'at the error limit' => [600, CheckItem::ERROR],
            'hours off' => [-7200, CheckItem::ERROR],
        ];
    }

    #[DataProvider('clockCases')]
    public function testClockSkewThresholds(?int $skew, string $expected): void
    {
        self::assertSame($expected, CheckEvaluator::clock($skew)->status);
    }

    public function testClockDirectionIsDescribed(): void
    {
        self::assertStringContainsString('geht nach', CheckEvaluator::clock(300)->summary);
        self::assertStringContainsString('geht vor', CheckEvaluator::clock(-300)->summary);
        self::assertStringContainsString('5 Minuten', CheckEvaluator::clock(300)->summary);
    }

    /**
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private static function tool(array $override = []): array
    {
        return $override + ['version' => '1.2.3', 'commit' => 'abc1234', 'php' => '8.3.1', 'missing_extensions' => [], 'missing_tables' => [], 'database_ok' => true, 'heartbeat' => 1_000_000];
    }

    /**
     * @param CheckItem[] $items
     */
    private static function byId(array $items, string $id): CheckItem
    {
        foreach ($items as $item) {
            if ($item->id === $id) {
                return $item;
            }
        }
        self::fail("no item {$id}");
    }

    public function testToolIsFineWhenEverythingIsThere(): void
    {
        $items = CheckEvaluator::tool(self::tool(), 1_000_030);

        self::assertSame(['tool_version', 'tool_php', 'tool_database', 'tool_scheduler'], array_map(static fn (CheckItem $i): string => $i->id, $items));
        foreach ($items as $item) {
            self::assertSame(CheckItem::OK, $item->status, $item->id);
        }
        self::assertStringContainsString('Version 1.2.3 (abc1234), PHP 8.3.1', self::byId($items, 'tool_version')->summary);
    }

    public function testMissingExtensionsAndTablesAreErrors(): void
    {
        $items = CheckEvaluator::tool(self::tool(['missing_extensions' => ['pdo_sqlite'], 'missing_tables' => ['settings'], 'commit' => null]), 1_000_030);

        self::assertSame(CheckItem::ERROR, self::byId($items, 'tool_php')->status);
        self::assertStringContainsString('pdo_sqlite', self::byId($items, 'tool_php')->summary);
        self::assertSame(CheckItem::ERROR, self::byId($items, 'tool_database')->status);
        self::assertStringContainsString('settings', self::byId($items, 'tool_database')->summary);
        self::assertStringNotContainsString('(', self::byId($items, 'tool_version')->summary, 'no commit, no brackets');
        self::assertSame(CheckItem::ERROR, self::byId(CheckEvaluator::tool(self::tool(['database_ok' => false]), 1_000_030), 'tool_database')->status);
    }

    public function testSchedulerHeartbeatThresholds(): void
    {
        $at = static fn (?int $beat, int $now): CheckItem => self::byId(CheckEvaluator::tool(self::tool(['heartbeat' => $beat]), $now), 'tool_scheduler');

        self::assertSame(CheckItem::OK, $at(1_000_000, 1_000_300)->status, 'exactly 5 minutes is still fine');
        self::assertSame(CheckItem::WARN, $at(1_000_000, 1_000_301)->status);
        self::assertStringContainsString('5 Minuten', $at(1_000_000, 1_000_301)->summary);
        self::assertSame(CheckItem::WARN, $at(null, 1_000_000)->status);
        self::assertStringContainsString('noch kein Lebenszeichen', $at(null, 1_000_000)->summary);
        self::assertSame(CheckItem::OK, $at(1_000_100, 1_000_000)->status, 'a heartbeat slightly in the future (clock jitter) is no problem');
    }

    public function testDurationWording(): void
    {
        self::assertSame('45 Sekunden', CheckEvaluator::duration(45));
        self::assertSame('10 Minuten', CheckEvaluator::duration(600));
        self::assertSame('3 Stunden', CheckEvaluator::duration(3 * 3600));
        self::assertSame('2 Tagen', CheckEvaluator::duration(2 * 86400));
    }
}
