<?php

declare(strict_types=1);

namespace App\Tests\Logs;

use App\Diagnostics\Redactor;
use App\Logs\LogLine;
use App\Logs\LogParser;
use App\Logs\LogView;
use App\Logs\ToolContainers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LogsTest extends TestCase
{
    /** one chunk of Docker's multiplexed log stream */
    private static function frame(int $stream, string $payload): string
    {
        return chr($stream) . "\0\0\0" . pack('N', strlen($payload)) . $payload;
    }

    public function testMultiplexedStreamIsSplitIntoLinesWithTime(): void
    {
        $raw = self::frame(1, "2026-10-30T10:04:05.123456789Z GET / 200\n2026-10-30T10:04:06Z second line\n")
            . self::frame(2, "2026-10-30T10:04:07.5Z [error] something broke\n");

        $lines = LogParser::parse($raw);

        self::assertCount(3, $lines);
        self::assertSame('GET / 200', $lines[0]->text);
        self::assertSame('second line', $lines[1]->text);
        self::assertSame('[error] something broke', $lines[2]->text);
        self::assertSame(LogLine::ERROR, $lines[2]->level);
        self::assertSame(LogLine::INFO, $lines[0]->level);
    }

    public function testTimeIsShownInBerlinTimeWinterAndSummer(): void
    {
        // 10:04:05 UTC: CET (+1) in winter, CEST (+2) in summer
        $winter = LogParser::parse("2026-01-15T10:04:05.1Z hello\n");
        $summer = LogParser::parse("2026-07-15T10:04:05.1Z hello\n");

        self::assertSame('15.01.2026 11:04:05', $winter[0]->timeIn());
        self::assertSame('15.07.2026 12:04:05', $summer[0]->timeIn());
        self::assertSame('15.07.2026 10:04:05', $summer[0]->timeIn('UTC'));
    }

    public function testPlainTextWithoutHeadersAndWithoutTimestampsStillWorks(): void
    {
        $lines = LogParser::parse("first\r\n\r\nsecond warning here\n");

        self::assertCount(2, $lines, 'blank lines are dropped, CRLF is understood');
        self::assertNull($lines[0]->time);
        self::assertSame('', $lines[0]->timeIn());
        self::assertSame(LogLine::WARN, $lines[1]->level);
    }

    public function testATruncatedFrameDoesNotLoseOrBreakTheRest(): void
    {
        $full = self::frame(1, "2026-10-30T10:00:00Z one\n");
        $raw = $full . substr(self::frame(1, "2026-10-30T10:00:01Z two\n"), 0, 20);

        $lines = LogParser::parse($raw);

        self::assertSame('one', $lines[0]->text);
        self::assertGreaterThanOrEqual(1, count($lines));
    }

    public function testEmptyLogGivesNoLines(): void
    {
        self::assertSame([], LogParser::parse(''));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function levels(): array
    {
        return [
            'nginx error' => ['2026/10/30 10:00:00 [error] 12#12: *1 connect() failed', LogLine::ERROR],
            'php fatal' => ['PHP Fatal error: Uncaught TypeError', LogLine::ERROR],
            'exception' => ['Stack trace: Exception in foo', LogLine::ERROR],
            'server error in an access line' => ['- [30/Oct/2026:10:00:00 +0000] "GET /index.php?x=1" 500', LogLine::ERROR],
            'not found is no problem' => ['- [30/Oct/2026:10:00:00 +0000] "GET /favicon.ico" 404', LogLine::INFO],
            'warning' => ['PHP Warning: Undefined array key', LogLine::WARN],
            'deprecated' => ['PHP Deprecated: Passing null', LogLine::WARN],
            'plain' => ['scheduler tick done: 0 updates', LogLine::INFO],
            'error_log is a setting name, not an error' => ['error_log = /proc/self/fd/2', LogLine::INFO],
            'errors=0 is not an error' => ['summary: errors=0', LogLine::INFO],
        ];
    }

    #[DataProvider('levels')]
    public function testClassification(string $text, string $expected): void
    {
        self::assertSame($expected, LogParser::classify($text));
    }

    public function testFilterKeepsOnlyErrorsAndWarnings(): void
    {
        $lines = LogParser::parse("fine\nPHP Warning: x\nall good\n[error] boom\n");

        $all = LogView::rows($lines, false, new Redactor(true));
        $problems = LogView::rows($lines, true, new Redactor(true));

        self::assertCount(4, $all);
        self::assertCount(2, $problems);
        self::assertSame(['warn', 'error'], array_column($problems, 'level'));
    }

    public function testLinesAreCleanedBeforeTheyAreShown(): void
    {
        $secret = 'tk_' . str_repeat('a1B2', 6);
        $raw = self::frame(1, implode("\n", [
            "2026-10-30T10:00:00Z login from 192.0.2.77 failed",
            "2026-10-30T10:00:01Z mail to someone@example.org bounced",
            "2026-10-30T10:00:02Z Authorization: Bearer abcdef1234567890",
            "2026-10-30T10:00:03Z token={$secret}",
            "2026-10-30T10:00:04Z reading C:\\Users\\Alice\\stack\\.env",
            "2026-10-30T10:00:05Z cannot open /home/Alice/stack/config.yaml",
            "2026-10-30T10:00:07Z 192.0.2.9 - 30/Oct/2026:10:00:07 +0000 \"GET /index.php\" 200",
            "2026-10-30T10:00:06Z fetched https://registry.private.example/v2/ and https://ghcr.io/v2/",
        ]) . "\n");

        $text = LogView::asText(['Dashboard' => LogView::rows(LogParser::parse($raw), false, new Redactor(true))], '30.10.2026 11:00:00');

        foreach (['192.0.2.77', 'someone@example.org', 'abcdef1234567890', $secret, 'Alice', 'Alice', 'registry.private.example'] as $leak) {
            self::assertStringNotContainsString($leak, $text, "{$leak} must not be shown");
        }
        self::assertStringContainsString('<ip-removed>', $text);
        self::assertStringContainsString('<email-removed>', $text);
        self::assertStringContainsString('https://ghcr.io/v2/', $text, 'public registries may stay');
        self::assertStringContainsString('30/Oct/2026:10:00:07 +0000', $text, 'the time of an access-log line is no address');
        self::assertStringNotContainsString('192.0.2.9', $text);
    }

    public function testTextVersionHasBerlinTimeLevelAndSectionHeaders(): void
    {
        $rows = LogView::rows(LogParser::parse("2026-01-15T10:04:05Z [error] x\n"), false, new Redactor(true));

        $text = LogView::asText(['Dashboard' => $rows, 'Scheduler' => []], '15.01.2026 11:10:00');

        self::assertStringContainsString("Stackwart log - 15.01.2026 11:10:00 (Europe/Berlin)\n", $text);
        self::assertStringContainsString("=== Dashboard (1 lines) ===\n15.01.2026 11:04:05  ERROR  [error] x\n", $text);
        self::assertStringContainsString('=== Scheduler (0 lines) ===', $text);
    }

    public function testOnlyTheOfferedLineCountsAreAccepted(): void
    {
        self::assertSame(100, LogView::validLines('100'));
        self::assertSame(1000, LogView::validLines(1000));
        self::assertSame(300, LogView::validLines('300'));
        self::assertSame(300, LogView::validLines('99999'), 'anything else falls back to the default');
        self::assertSame(300, LogView::validLines(null));
        self::assertSame(300, LogView::validLines('abc'));
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function entry(string $id, string $command, string $imageId, string $dataVolume, array $extra = []): array
    {
        return $extra + [
            'Id' => $id,
            'ImageID' => $imageId,
            'Command' => $command,
            'Mounts' => [
                ['Type' => 'volume', 'Name' => $dataVolume, 'Destination' => '/data'],
                ['Type' => 'volume', 'Name' => 'any-backups', 'Destination' => '/backups'],
            ],
        ];
    }

    public function testToolContainersAreFoundByImageAndDataVolumeNotByName(): void
    {
        $own = ['Id' => 'dash1', 'Image' => 'sha256:aaa', 'Mounts' => [['Type' => 'volume', 'Name' => 'x-data', 'Destination' => '/data']]];
        $list = [
            self::entry('sched1', 'docker-entrypoint.sh scheduler', 'sha256:aaa', 'x-data', ['Names' => ['/whatever-name']]),
            self::entry('dash1', 'docker-entrypoint.sh', 'sha256:aaa', 'x-data'),
            self::entry('other-instance', 'docker-entrypoint.sh', 'sha256:aaa', 'y-data'),
            self::entry('foreign-image', 'redis-server', 'sha256:bbb', 'x-data'),
            ['Id' => 'no-mounts', 'ImageID' => 'sha256:aaa', 'Command' => 'x', 'Mounts' => []],
        ];

        $found = ToolContainers::select($own, $list);

        self::assertSame([['id' => 'dash1', 'role' => 'Dashboard'], ['id' => 'sched1', 'role' => 'Scheduler']], $found);
    }

    public function testBindMountedDataFolderIsAlsoRecognised(): void
    {
        $own = ['Id' => 'd', 'Image' => 'sha256:aaa', 'Mounts' => [['Type' => 'bind', 'Source' => '/srv/ut/data', 'Destination' => '/data']]];
        $list = [
            ['Id' => 'd', 'ImageID' => 'sha256:aaa', 'Command' => 'run', 'Mounts' => [['Type' => 'bind', 'Source' => '/srv/ut/data', 'Destination' => '/data']]],
            ['Id' => 's', 'ImageID' => 'sha256:aaa', 'Command' => 'run scheduler', 'Mounts' => [['Type' => 'bind', 'Source' => '/srv/ut/data', 'Destination' => '/data']]],
            ['Id' => 'x', 'ImageID' => 'sha256:aaa', 'Command' => 'run', 'Mounts' => [['Type' => 'bind', 'Source' => '/srv/other', 'Destination' => '/data']]],
        ];

        self::assertSame(['d', 's'], array_column(ToolContainers::select($own, $list), 'id'));
    }

    public function testSeveralOfOneRoleAreNumbered(): void
    {
        $own = ['Id' => 'a', 'Image' => 'sha256:aaa', 'Mounts' => [['Name' => 'v', 'Destination' => '/data']]];
        $list = [
            self::entry('a', 'run', 'sha256:aaa', 'v'),
            self::entry('b', 'run', 'sha256:aaa', 'v'),
            self::entry('c', 'run scheduler', 'sha256:aaa', 'v'),
        ];

        self::assertSame(['Dashboard 1', 'Dashboard 2', 'Scheduler'], array_column(ToolContainers::select($own, $list), 'role'));
    }

    public function testWithoutADataMountNothingIsGuessed(): void
    {
        $own = ['Id' => 'a', 'Image' => 'sha256:aaa', 'Mounts' => []];

        self::assertSame([], ToolContainers::select($own, [self::entry('a', 'run', 'sha256:aaa', 'v')]));
    }
}
