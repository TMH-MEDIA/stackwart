<?php

declare(strict_types=1);

namespace App\Tests\Status;

use App\Status\ContainerStatus;
use App\Status\DisplayVersion;
use App\Status\ServiceState;
use App\Version\VersionUpdate;
use PHPUnit\Framework\TestCase;

final class ServiceStateTest extends TestCase
{
    private static function date(int $t): string
    {
        return gmdate('d.m.', $t);
    }

    private static function state(ContainerStatus $s): array
    {
        return ServiceState::of($s, self::date(...));
    }

    private static function svc(string $image = 'redis:7', string $state = 'running', ?string $status = 'up_to_date', bool $update = false, ?string $error = null, ?VersionUpdate $version = null, ?string $detail = null): ContainerStatus
    {
        return new ContainerStatus('svc', $state, $image, null, 'monitor', 'unless-stopped', $status, null, $update, $detail, null, $error, null, $version);
    }

    public function testTheOneWordPerService(): void
    {
        self::assertSame('Aktuell', self::state(self::svc())['label']);
        self::assertSame('Update bereit', self::state(self::svc(update: true))['label']);
        self::assertSame('Fehler', self::state(self::svc(error: 'registry down'))['label']);
        self::assertSame('Gestoppt', self::state(self::svc(state: 'exited'))['label']);
        self::assertSame('Nicht prüfbar', self::state(self::svc(status: 'not_checkable', detail: 'lokal gebaut'))['label']);
    }

    public function testAPinnedServiceIsAFixedVersionWithTheExplanationAsTooltip(): void
    {
        $state = self::state(self::svc(image: 'n8nio/n8n@sha256:abc', status: 'pinned'));

        self::assertSame('Feste Version', $state['label']);
        self::assertSame(ServiceState::PINNED_EXPLANATION, $state['title']);
        self::assertStringContainsString('Digest', $state['title']);
        self::assertStringContainsString('Update-Plan', $state['title']);
    }

    public function testANewerVersionThatStillWaitsShowsUntilWhen(): void
    {
        $version = new VersionUpdate('2.37.11', null, null, null, 'n8nio/n8n', waitingTag: '2.37.14', waitingUntil: gmmktime(0, 0, 0, 11, 3, 2026));

        $state = self::state(self::svc(version: $version));

        self::assertSame('Wartet bis 03.11.', $state['label']);
    }

    public function testAnUpdateBeatsWaiting(): void
    {
        $version = new VersionUpdate('2.37.11', '2.40.0', 'minor', null, 'n8nio/n8n', waitingTag: '2.40.1', waitingUntil: 1);

        self::assertSame('Update bereit', self::state(self::svc(update: true, version: $version))['label']);
    }

    public function testVersionsAreShownShort(): void
    {
        self::assertSame('2.46.0', DisplayVersion::of(self::svc(image: 'n8nio/n8n:2.46.0')));
        self::assertSame('0.11.4', DisplayVersion::of(self::svc(image: 'ghcr.io/x/y:v0.11.4')));
        self::assertSame('latest', DisplayVersion::of(self::svc(image: 'nginx')));
        self::assertSame('2025-latest', DisplayVersion::of(self::svc(image: 'x/y:2025-latest')));
        self::assertSame('3.11-slim', DisplayVersion::of(self::svc(image: 'python:3.11-slim')));
        self::assertSame('2.37.11', DisplayVersion::of(self::svc(image: 'n8nio/n8n:2.37.11@sha256:abcdef', version: new VersionUpdate('2.37.11', null, null, null, 'n8nio/n8n'))));
        self::assertSame('2.44.6', DisplayVersion::of(self::svc(image: 'n8nio/n8n:2.44.6@sha256:abcdef')), 'a digest after the tag is not shown');
    }

    public function testAServiceOnAFixedDigestShowsTheVersionItsImageLabelNames(): void
    {
        $status = new ContainerStatus('q', 'running', 'qdrant/qdrant@sha256:abcdef0123', null, 'monitor', 'unless-stopped', 'pinned', null, false, null, null, null, null, null, null, 'v1.20.0');

        self::assertSame('1.20.0', DisplayVersion::of($status));
        self::assertSame('2.46.0', DisplayVersion::of(self::svc(image: 'n8nio/n8n:2.46.0')), 'a tag still wins where there is one');
    }

    public function testNoVersionToShowIsADash(): void
    {
        self::assertSame('-', DisplayVersion::of(self::svc(image: 'n8nio/n8n@sha256:abcdef0123')));
        self::assertSame('-', DisplayVersion::of(self::svc(image: 'sha256:' . str_repeat('a', 64))));
        self::assertSame('-', DisplayVersion::of(self::svc(image: '0123456789ab')));
    }
}
