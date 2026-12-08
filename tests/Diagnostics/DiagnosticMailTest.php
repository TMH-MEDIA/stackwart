<?php

declare(strict_types=1);

namespace App\Tests\Diagnostics;

use App\Diagnostics\DiagnosticMail;
use PHPUnit\Framework\TestCase;

final class DiagnosticMailTest extends TestCase
{
    /**
     * @return array<string, mixed> a report in the shape of DiagnosticReport::build()
     */
    private static function report(int $services = 3, string $error = 'Registry nicht erreichbar'): array
    {
        $list = [];
        for ($i = 1; $i <= $services; $i++) {
            $list[] = [
                'name' => "container-{$i}",
                'state' => 'running',
                'image' => "example/app-{$i}:2.{$i}.0",
                'managed_by_compose' => $i % 2 === 0,
                'check_result' => 'update_available',
                'update_available' => true,
                'version_in_use' => "2.{$i}.0",
                'newer_version' => "2.{$i}.9",
                'error' => $error,
            ];
        }

        return [
            'schema' => 'stackwart-diagnostics/1',
            'created_at' => '2026-10-29T10:00:00Z',
            'tool' => ['version' => '0.1.0-beta', 'commit' => null],
            'privacy' => ['container_names' => 'replaced'],
            'system' => ['php_version' => '8.3.30'],
            'docker' => ['engine_version' => '29.0.1', 'platform' => 'Docker Desktop 4.85.0 (1)', 'os' => 'linux', 'arch' => 'amd64'],
            'docker_desktop' => ['is_docker_desktop' => true, 'installed' => '4.85.0', 'latest' => '4.96.3', 'update_available' => true],
            'last_check' => '2026-10-29T09:55:00Z',
            'services' => $list,
            'last_run' => ['status' => 'finished', 'started' => '2026-10-28T20:00:00Z', 'items' => [['name' => 'container-1', 'state' => 'updated', 'message' => 'aktualisiert']]],
            'backups' => [['container' => 'container-1', 'status' => 'failed', 'error' => 'kein Platz']],
        ];
    }

    private static function bodyOf(string $url): string
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return (string) $query['body'];
    }

    public function testTheSummaryIsReadableText(): void
    {
        $text = DiagnosticMail::summary(self::report(2));

        self::assertStringContainsString('Stackwart Diagnosebericht (Kurzfassung)', $text);
        self::assertStringContainsString('Tool 0.1.0-beta, PHP 8.3.30 | Docker 29.0.1', $text);
        self::assertStringContainsString('Docker Desktop 4.85.0 -> 4.96.3 verfügbar', $text);
        self::assertStringContainsString('Dienste (2):', $text);
        self::assertStringContainsString('- container-1 | example/app-1:2.1.0 | running | update_available | Update 2.1.0 -> 2.1.9 | FEHLER: Registry nicht erreichbar', $text);
        self::assertStringContainsString('Compose', $text);
        self::assertStringContainsString('Letzter Update-Lauf: finished seit', $text);
        self::assertStringContainsString('- container-1: updated - aktualisiert', $text);
        self::assertStringContainsString('Backups mit Problemen:', $text);
    }

    public function testTheFileNameCarriesTheDateOfTheReport(): void
    {
        self::assertSame('stackwart-diagnose-2026-10-29.json', DiagnosticMail::fileName(self::report()));
        self::assertMatchesRegularExpression('/^stackwart-diagnose-\d{4}-\d{2}-\d{2}\.json$/', DiagnosticMail::fileName([]));
    }

    public function testAShortReportFitsCompletelyAndTheMailAsksForTheAttachment(): void
    {
        $url = DiagnosticMail::mailtoUrl(self::report(1));

        self::assertStringStartsWith('mailto:' . DiagnosticMail::ADDRESS . '?subject=Stackwart%20Diagnosebericht&body=', $url);
        self::assertLessThanOrEqual(DiagnosticMail::MAX_LINK_LENGTH, strlen($url));
        $body = self::bodyOf($url);
        self::assertStringStartsWith('Bitte die heruntergeladene Datei stackwart-diagnose-2026-10-29.json anhängen (aus dem Download-Ordner hineinziehen).', $body);
        self::assertStringContainsString("Dienste (1):\r\n- container-1", $body, 'line breaks are CRLF');
        self::assertStringContainsString('Strg+V', $body);
        self::assertStringNotContainsString('gekürzt', $body, 'nothing was cut, so nothing says so');
        self::assertStringContainsString('verfügbar', $body, 'umlauts survive the encoding');
    }

    public function testALongReportIsCutToASafeLengthAndSaysSo(): void
    {
        $url = DiagnosticMail::mailtoUrl(self::report(60));

        self::assertLessThanOrEqual(DiagnosticMail::MAX_LINK_LENGTH, strlen($url), 'length counted AFTER encoding');
        self::assertGreaterThan(DiagnosticMail::MAX_LINK_LENGTH - 400, strlen($url), 'but it uses what it may');
        $body = self::bodyOf($url);
        self::assertStringStartsWith('Bitte die heruntergeladene Datei', $body, 'the request for the attachment is never cut');
        self::assertStringContainsString(DiagnosticMail::CUT_NOTE, $body);
        self::assertStringContainsString('Strg+V', $body, 'the clipboard hint is still there at the end');
        self::assertStringContainsString('Stackwart Diagnosebericht (Kurzfassung)', $body);
    }

    public function testNeverCutsInsideAMultiByteCharacterOrAPercentSequence(): void
    {
        // every character is a 2-3 byte UTF-8 character, i.e. 6-9 encoded characters
        $report = self::report(1, str_repeat('ÄÖÜäöüß€ ', 400));

        for ($limit = 1000; $limit < 1100; $limit++) {
            $url = DiagnosticMail::mailtoUrl($report, null, $limit);

            self::assertLessThanOrEqual($limit, strlen($url));
            self::assertSame(1, preg_match('//u', rawurldecode($url)), "decodes to valid UTF-8 at limit {$limit}");
            self::assertSame(1, preg_match('/^[A-Za-z0-9._~:@?&=%\-]+$/', $url), 'only URL-safe characters');
            self::assertSame(0, preg_match('/%(?![0-9A-F]{2})/', $url), 'every % starts a complete %XX');
        }
    }

    public function testTheCutEndsAtALineWhereThatIsPossible(): void
    {
        $body = self::bodyOf(DiagnosticMail::mailtoUrl(self::report(60)));
        $beforeNote = substr($body, 0, (int) strpos($body, DiagnosticMail::CUT_NOTE));

        self::assertStringEndsWith('Registry nicht erreichbar', rtrim($beforeNote), 'the last line before the note is a complete line');
    }

    public function testTheAddressIsInOnePlaceOnly(): void
    {
        self::assertSame('kontakt@tmh-media.info', DiagnosticMail::ADDRESS);
        self::assertSame('Stackwart Diagnosebericht', DiagnosticMail::SUBJECT);
    }
}
