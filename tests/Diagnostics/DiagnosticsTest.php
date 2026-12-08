<?php

declare(strict_types=1);

namespace App\Tests\Diagnostics;

use App\Diagnostics\DiagnosticReport;
use App\Diagnostics\Redactor;
use App\Status\ContainerStatus;
use App\Version\VersionUpdate;
use PHPUnit\Framework\TestCase;

final class DiagnosticsTest extends TestCase
{
    public function testContainerNamesBecomeStableAliases(): void
    {
        $r = new Redactor();

        self::assertSame('container-1', $r->name('bridge-a'));
        self::assertSame('container-2', $r->name('n8n'));
        self::assertSame('container-1', $r->name('bridge-a'), 'same name, same label');
        self::assertSame('n8n', (new Redactor(keepNames: true))->name('n8n'));
    }

    public function testNamesInsideTextAreReplacedButImageNamesAreNot(): void
    {
        $r = new Redactor();
        $r->name('n8n');
        $r->name('bridge-b');

        $text = $r->text('recreate of "n8n" failed for image n8nio/n8n:2.37.11, see bridge-b');

        self::assertSame('recreate of "container-1" failed for image n8nio/n8n:2.37.11, see container-2', $text);
    }

    public function testPrivateRegistriesAreHiddenPublicOnesKept(): void
    {
        $r = new Redactor();

        self::assertSame('php:8.3-cli-alpine', $r->image('php:8.3-cli-alpine'), 'no registry part: nothing to hide');
        self::assertSame('redis:7', $r->image('redis:7'));
        self::assertSame('python@sha256:abc', $r->image('python@sha256:abc'));
        self::assertSame('n8nio/n8n:2.37.11', $r->image('n8nio/n8n:2.37.11'));
        self::assertSame('ghcr.io/example/app-b@sha256:abc', $r->image('ghcr.io/example/app-b@sha256:abc'));
        self::assertSame('mcr.microsoft.com/mssql/server:2025-latest', $r->image('mcr.microsoft.com/mssql/server:2025-latest'));
        self::assertSame('<private-registry>/app-a:1.4', $r->image('registry.example.com/project/app-a:1.4'));
        self::assertSame('<private-registry>/x:1', $r->image('localhost:5000/x:1'));
    }

    public function testSecretsAddressesAndUserNamesAreCutOutOfFreeText(): void
    {
        $r = new Redactor();

        $dirty = 'request failed: Authorization: Bearer abc.DEF-123_xyz; token=tk_exampleexampleexample0001 '
            . 'to http://admin:hunter2@192.168.1.20:2586/stackwart by alice@example.com '
            . 'path /run/desktop/mnt/host/f/Users/Alice/Projekt and C:\\Users\\Alice\\Desktop, ipv6 fe80:0:0:0:1:2:3:4';
        $clean = $r->text($dirty);

        foreach (['abc.DEF', 'tk_example', 'hunter2', '192.168', 'example.com', 'Alice', 'fe80'] as $secret) {
            self::assertStringNotContainsString($secret, $clean, "leaked: {$secret}");
        }
        self::assertStringContainsString('request failed', $clean, 'the useful part stays');
    }

    public function testReportContainsWhatHelpsAndNothingThatIdentifiesTheUser(): void
    {
        $statuses = [
            new ContainerStatus('bridge-a', 'running', 'n8nio/n8n:2.37.11', 'compose', 'monitor', 'unless-stopped', 'up_to_date', 'monitored', true, null, 'von Compose verwaltet', null, null, new VersionUpdate('2.37.11', '2.45.3', 'minor', null, 'n8nio/n8n')),
            new ContainerStatus('worker', 'running', 'registry.example.com/project/app-a:1.4', null, 'monitor', 'no', null, null, false, null, null, 'Registry nicht erreichbar: 10.0.0.5:5000 connection refused'),
        ];
        $job = ['status' => 'finished', 'startedAt' => 1_700_000_000, 'items' => [['name' => 'worker', 'state' => 'failed', 'message' => 'worker: boom at 10.0.0.5']]];

        $report = (new DiagnosticReport())->build(
            new Redactor(),
            $statuses,
            1_700_000_000,
            null,
            ['Version' => '29.0.0', 'ApiVersion' => '1.51', 'Os' => 'linux', 'Arch' => 'amd64', 'KernelVersion' => '6.6.87.2-microsoft-standard-WSL2'],
            ['default_policy' => 'monitor'],
            $job,
            [['container_name' => 'worker', 'status' => 'failed', 'error_message' => 'volume of worker not found']],
        );
        $json = DiagnosticReport::toJson($report);

        self::assertStringContainsString('"newer_version": "2.45.3"', $json);
        self::assertStringContainsString('"managed_by_compose": true', $json);
        self::assertStringContainsString('6.6.87.2-microsoft-standard-WSL2', $json);
        foreach (['bridge-a', 'registry.example.com', '10.0.0.5', '"worker"'] as $identifying) {
            self::assertStringNotContainsString($identifying, $json, "leaked: {$identifying}");
        }
        self::assertStringContainsString('container-1', $json);
        self::assertStringContainsString('<private-registry>/app-a:1.4', $json);
    }
}
