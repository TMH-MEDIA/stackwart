<?php

declare(strict_types=1);

namespace App\Tests\Docker;

use App\Docker\DesktopRecheck;
use App\Docker\DockerDesktopStatus;
use App\Docker\DockerDesktopStatusProvider;
use PHPUnit\Framework\TestCase;

final class DesktopRecheckTest extends TestCase
{
    public function testAfterAnInstallationTheStoredResultIsReplaced(): void
    {
        $fresh = $this->desktop('4.98.0', updateAvailable: false);

        $result = DesktopRecheck::ifReinstalled($this->desktop('4.85.0', updateAvailable: true), static fn () => 'Docker Desktop 4.98.0 (123456)', $this->checkerReturning($fresh));

        self::assertSame($fresh, $result);
    }

    public function testNothingIsAskedWhileTheInstalledVersionIsTheSame(): void
    {
        $checker = $this->createMock(DockerDesktopStatusProvider::class);
        $checker->expects(self::never())->method('check');

        self::assertNull(DesktopRecheck::ifReinstalled($this->desktop('4.98.0', updateAvailable: false), static fn () => 'Docker Desktop 4.98.0 (123456)', $checker));
    }

    public function testADockerThatDoesNotAnswerLeavesTheStoredResultAlone(): void
    {
        $result = DesktopRecheck::ifReinstalled($this->desktop('4.85.0', updateAvailable: true), static fn () => throw new \RuntimeException('restarting'), $this->checkerReturning($this->desktop('9.9.9', updateAvailable: false)));

        self::assertNull($result);
    }

    public function testAPlainEngineOrAnUnreadableNameIsLeftAlone(): void
    {
        $checker = $this->checkerReturning($this->desktop('9.9.9', updateAvailable: false));
        $plain = new DockerDesktopStatus(false, '29.0', null, null, null, false, 'https://example.test');

        self::assertNull(DesktopRecheck::ifReinstalled($plain, static fn () => 'Docker Desktop 4.98.0 (1)', $checker));
        self::assertNull(DesktopRecheck::ifReinstalled($this->desktop('4.85.0', updateAvailable: true), static fn () => 'Docker Engine - Community', $checker));
    }

    private function desktop(string $installed, bool $updateAvailable): DockerDesktopStatus
    {
        return new DockerDesktopStatus(true, '29.0', $installed, '4.98.0', '2026-11-20', $updateAvailable, 'https://example.test');
    }

    private function checkerReturning(DockerDesktopStatus $status): DockerDesktopStatusProvider
    {
        $checker = $this->createStub(DockerDesktopStatusProvider::class);
        $checker->method('check')->willReturn($status);

        return $checker;
    }
}
