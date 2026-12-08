<?php

declare(strict_types=1);

namespace App\Tests\Status;

use App\Status\ContainerStatus;
use App\Status\DisplayVersion;
use App\Version\VersionTag;
use App\Version\VersionUpdate;
use PHPUnit\Framework\TestCase;

/**
 * The label "org.opencontainers.image.version" of many images (Ollama, Playwright) is inherited from
 * the Ubuntu base image: "24.04" is the operating system, not the application.
 */
final class DisplayVersionOsLabelTest extends TestCase
{
    private static function svc(string $image, ?string $label = null, ?VersionUpdate $version = null): ContainerStatus
    {
        return new ContainerStatus('svc', 'running', $image, null, 'monitor', 'unless-stopped', 'pinned', null, false, null, null, null, null, $version, null, $label);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function labels(): array
    {
        return [
            'ubuntu LTS' => ['24.04', true],
            'older ubuntu LTS' => ['20.04', true],
            'ubuntu interim' => ['25.10', true],
            'before 2018' => ['16.04', false],
            'other month, a real version' => ['24.05', false],
            'three parts' => ['24.04.1', false],
            'an application version' => ['0.12.3', false],
            'a short application version' => ['3.12', false],
            'v prefix' => ['v24.04', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('labels')]
    public function testOnlyTheUbuntuSchemeIsTakenForAnOperatingSystem(string $label, bool $isOs): void
    {
        self::assertSame($isOs, VersionTag::isOsBaseVersion($label, 'ollama/ollama'));
    }

    public function testTheOperatingSystemsOwnImagesKeepTheirLabel(): void
    {
        self::assertFalse(VersionTag::isOsBaseVersion('24.04', 'ubuntu'));
        self::assertFalse(VersionTag::isOsBaseVersion('24.04', 'library/ubuntu'));
        self::assertFalse(VersionTag::isOsBaseVersion('24.04', 'docker.io/library/ubuntu'));
        self::assertTrue(VersionTag::isOsBaseVersion('24.04', 'myorg/ubuntu-tools'));
    }

    public function testAnOsLabelIsNotShownAsTheVersionOfADigestPinnedService(): void
    {
        self::assertSame('-', DisplayVersion::of(self::svc('ollama/ollama@sha256:abcdef', '24.04')));
        self::assertSame('-', DisplayVersion::of(self::svc('sha256:' . str_repeat('a', 64), '24.04')));
    }

    public function testTheVersionOfTheComposeFileTakesItsPlaceWhenThereIsOne(): void
    {
        self::assertSame('0.12.3', DisplayVersion::of(self::svc('ollama/ollama@sha256:abcdef', '24.04'), 'v0.12.3'));
    }

    public function testARealLabelStillCounts(): void
    {
        self::assertSame('0.12.3', DisplayVersion::of(self::svc('ollama/ollama@sha256:abcdef', '0.12.3')));
        self::assertSame('24.04', DisplayVersion::of(self::svc('ubuntu@sha256:abcdef', '24.04')), 'for the Ubuntu image itself 24.04 IS the version');
    }

    public function testAnOsVersionStoredByAnEarlierCheckAsTheCurrentVersionIsIgnoredToo(): void
    {
        // the status cache of an installation that has not checked again yet
        $stale = new VersionUpdate('24.04', null, null, null, 'ollama/ollama');

        self::assertSame('-', DisplayVersion::of(self::svc('ollama/ollama@sha256:abcdef', null, $stale)));
        self::assertSame('2.37.11', DisplayVersion::of(self::svc('n8nio/n8n:2.37.11', null, new VersionUpdate('2.37.11', null, null, null, 'n8nio/n8n'))));
    }

    public function testATagStillWinsOverNothing(): void
    {
        self::assertSame('latest', DisplayVersion::of(self::svc('ollama/ollama', '24.04')));
        self::assertSame('0.12.3', DisplayVersion::of(self::svc('ollama/ollama:0.12.3@sha256:abcdef', '24.04')));
    }
}
