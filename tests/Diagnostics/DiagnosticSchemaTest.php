<?php

declare(strict_types=1);

namespace App\Tests\Diagnostics;

use App\Check\CheckItem;
use App\Check\CheckReport;
use App\Diagnostics\DiagnosticReport;
use App\Diagnostics\Redactor;
use App\Docker\DockerDesktopStatus;
use App\Status\ContainerStatus;
use App\Version\VersionUpdate;
use PHPUnit\Framework\TestCase;

/**
 * The report is read by programs too: the shape is a contract (REFERENCE.md, "Diagnostic report").
 */
final class DiagnosticSchemaTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function report(bool $keepNames = false, ?string $commit = 'abc1234'): array
    {
        $statuses = [
            new ContainerStatus('n8n', 'running', 'n8nio/n8n:2.37.11', 'stack', 'monitor', 'unless-stopped', 'update_available', 'monitored', true, null, 'von Compose verwaltet', null, null, new VersionUpdate('2.37.11', '2.45.3', 'minor', '3.0.1', 'n8nio/n8n', waitingTag: '2.46.0', waitingUntil: 1_800_000_000)),
            new ContainerStatus('free', 'running', 'redis:7', null, 'monitor', 'no', 'update_available', 'monitored', true),
            new ContainerStatus('worker', 'running', 'registry.example.com/project/app-a:1.4', null, 'monitor', 'no', null, null, false, null, null, 'Registry nicht erreichbar: 10.0.0.5:5000 connection refused'),
        ];
        $desktop = new DockerDesktopStatus(true, '29.0', '4.85.0', null, null, false, 'https://example.test', 'Update-Feed konnte nicht gelesen werden von https://secret.example.org/feed');
        $job = ['status' => 'finished', 'startedAt' => 1_700_000_000, 'finishedAt' => 1_700_000_100, 'items' => [
            ['name' => 'worker', 'state' => 'failed', 'message' => 'worker: boom at 10.0.0.5'],
            ['name' => 'free', 'state' => 'updated', 'message' => 'aktualisiert'],
        ]];

        return (new DiagnosticReport())->build(
            new Redactor($keepNames),
            $statuses,
            1_700_000_000,
            $desktop,
            ['Version' => '29.0.0', 'ApiVersion' => '1.51', 'Platform' => ['Name' => 'Docker Desktop 4.85.0 (1)'], 'Os' => 'linux', 'Arch' => 'amd64', 'KernelVersion' => '6.6.87.2-microsoft-standard-WSL2'],
            ['default_policy' => 'monitor'],
            $job,
            [['container_name' => 'worker', 'status' => 'failed', 'error_message' => 'volume of worker not found'], ['container_name' => 'free', 'status' => 'success', 'error_message' => null]],
            $commit,
        );
    }

    public function testTheSectionsAndTheirKeysAreStable(): void
    {
        $r = $this->report();

        self::assertSame(
            ['schema', 'created_at', 'tool', 'privacy', 'system', 'docker', 'docker_desktop', 'last_check', 'services', 'plan', 'last_run', 'backups', 'settings', 'system_check', 'errors'],
            array_keys($r),
        );
        self::assertSame('stackwart-diagnostics/2', $r['schema']);
        self::assertSame(DiagnosticReport::SCHEMA, $r['schema']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $r['created_at'], 'UTC, ISO 8601');
        self::assertSame(['version' => DiagnosticReport::TOOL_VERSION, 'commit' => 'abc1234'], $r['tool']);
        self::assertSame(['container_names' => 'replaced', 'removed' => 'private registries, addresses, tokens and user names'], $r['privacy']);
        self::assertSame(['engine_version', 'api_version', 'platform', 'os', 'arch', 'kernel'], array_keys($r['docker']));
        self::assertSame(['is_docker_desktop', 'installed', 'latest', 'update_available', 'note'], array_keys($r['docker_desktop']));
        self::assertSame(['updates_available', 'can_apply', 'cannot_apply', 'waiting', 'newer_major'], array_keys($r['plan']));
        self::assertSame(['status', 'started', 'finished', 'items'], array_keys($r['last_run']));
        self::assertSame('2023-11-14T22:13:20Z', $r['last_check']);
    }

    public function testEveryServiceHasAllKeysEvenWhenEmpty(): void
    {
        $keys = ['name', 'state', 'image', 'managed_by_compose', 'restart_policy', 'update_policy', 'check_result', 'update_available', 'version_in_use', 'newer_version', 'newer_major', 'waiting_version', 'cannot_apply_because', 'detail', 'error'];

        foreach ($this->report()['services'] as $service) {
            self::assertSame($keys, array_keys($service), 'a reader can rely on the keys; missing values are null');
        }
        self::assertNull($this->report()['services'][1]['newer_version']);
        self::assertSame('2.45.3', $this->report()['services'][0]['newer_version']);
        self::assertSame('3.0.1', $this->report()['services'][0]['newer_major']);
        self::assertSame('2.46.0', $this->report()['services'][0]['waiting_version']);
    }

    public function testThePlanSummarisesWhatCanBeDone(): void
    {
        $plan = $this->report()['plan'];

        self::assertSame(2, $plan['updates_available']);
        self::assertSame(['container-2'], $plan['can_apply']);
        self::assertSame(['container-1'], $plan['cannot_apply']);
        self::assertSame(['container-1'], $plan['waiting']);
        self::assertSame(['container-1'], $plan['newer_major']);
    }

    public function testErrorsAreCollectedInOnePlaceAndCleaned(): void
    {
        $r = $this->report();
        $json = DiagnosticReport::toJson($r);

        $sources = array_column($r['errors'], 'source');
        self::assertContains('service', $sources);
        self::assertContains('update_run', $sources);
        self::assertContains('backup', $sources);
        self::assertContains('docker_desktop', $sources);
        foreach ($r['errors'] as $error) {
            self::assertSame(['source', 'name', 'message'], array_keys($error));
        }
        foreach (['10.0.0.5', 'secret.example.org', 'registry.example.com', '"worker"'] as $identifying) {
            self::assertStringNotContainsString($identifying, $json, "leaked: {$identifying}");
        }
    }

    public function testEmptySectionsStayPresent(): void
    {
        $r = (new DiagnosticReport())->build(new Redactor(), [], null, null, [], [], null, []);

        self::assertSame([], $r['services']);
        self::assertSame([], $r['backups']);
        self::assertSame([], $r['errors']);
        self::assertNull($r['docker_desktop']);
        self::assertNull($r['last_run']);
        self::assertNull($r['last_check']);
        self::assertNull($r['tool']['commit']);
        self::assertSame(0, $r['plan']['updates_available']);
        self::assertArrayHasKey('settings', $r);
    }

    public function testRealNamesOnlyWhenAskedFor(): void
    {
        self::assertSame('included', $this->report(true)['privacy']['container_names']);
        self::assertSame('n8n', $this->report(true)['services'][0]['name']);
        self::assertSame('container-1', $this->report(false)['services'][0]['name']);
    }

    public function testTheJsonKeepsUmlautsReadable(): void
    {
        $r = $this->report();
        $r['settings'] = ['note' => 'Prüfung läuft'];

        self::assertStringContainsString('Prüfung läuft', DiagnosticReport::toJson($r));
    }

    public function testHostNamesInWebAddressesAreRemovedExceptWellKnownPublicOnes(): void
    {
        $r = new Redactor();

        self::assertSame('Get https://<host-removed>/v2/: timeout', $r->text('Get https://registry.example.com/v2/: timeout'));
        self::assertSame('http://<host-removed>:5000/x', $r->text('http://files.example.com:5000/x'));
        self::assertSame('Get https://registry-1.docker.io/v2/: EOF', $r->text('Get https://registry-1.docker.io/v2/: EOF'));
        self::assertSame('https://registry.ollama.ai/v2/library/x', $r->text('https://registry.ollama.ai/v2/library/x'));
    }

    public function testIpv6AddressesAreRemovedButTimesAndCodeNamesStay(): void
    {
        $r = new Redactor();

        self::assertSame('from <ip-removed> and <ip-removed> and <ip-removed>', $r->text('from fe80::1 and ::1 and fe80:0:0:0:1:2:3:4'));
        self::assertSame('10.0.0.1 - 30/Oct/2026:10:04:05 +0000', str_replace('<ip-removed>', '10.0.0.1', $r->text('10.0.0.1 - 30/Oct/2026:10:04:05 +0000')), 'an access-log time is no IPv6 address');
        self::assertSame('Foo::bar() at 10:04:05', $r->text('Foo::bar() at 10:04:05'));
    }

    public function testWithoutASystemCheckTheSectionIsNull(): void
    {
        self::assertNull($this->report()['system_check']);
    }

    public function testTheSystemCheckGoesIntoTheReportCleanedAndErrorsAreListed(): void
    {
        $check = new CheckReport([
            new CheckItem('docker', 'Zugriff auf Docker', CheckItem::OK, 'Docker 27.0 (API 1.46), 3 Container, Docker Desktop: nein', 'ausführlich', ''),
            new CheckItem('ollama', 'Ollama', CheckItem::ERROR, 'Ollama antwortet nicht (Failed to connect to 192.0.2.50 port 11434, Datei C:\Users\Alice\x)', 'Erklärung', 'Abhilfe'),
            new CheckItem('disk', 'Freier Speicherplatz', CheckItem::WARN, 'Frei: 3 GB von 100 GB', 'eng', 'Platz schaffen'),
        ], 1_700_000_000);

        $r = (new DiagnosticReport())->build(new Redactor(), [], null, null, [], [], null, [], null, $check);

        $section = $r['system_check'];
        self::assertSame(['finished', 'verdict', 'errors', 'warnings', 'items'], array_keys($section));
        self::assertSame('2023-11-14T22:13:20Z', $section['finished']);
        self::assertSame('2 Hinweise (1 Fehler, 1 Warnung)', $section['verdict']);
        self::assertSame([1, 1], [$section['errors'], $section['warnings']]);
        self::assertSame(['id', 'title', 'status', 'summary'], array_keys($section['items'][0]), 'explanations and remedies are fixed texts: not needed in the report');
        self::assertSame(['docker', 'ollama', 'disk'], array_column($section['items'], 'id'));

        $json = DiagnosticReport::toJson($r);
        self::assertStringNotContainsString('192.0.2.50', $json);
        self::assertStringNotContainsString('Alice', $json);
        self::assertSame([['source' => 'system_check', 'name' => 'ollama', 'message' => $section['items'][1]['summary']]], $r['errors'], 'an error of the check also shows up in the list of errors');
    }
}
