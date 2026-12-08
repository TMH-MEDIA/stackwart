<?php

declare(strict_types=1);

namespace App\Tests\Docker;

use App\Docker\DockerClient;
use App\Docker\DockerDesktopChecker;
use PHPUnit\Framework\TestCase;

final class DockerDesktopCheckerTest extends TestCase
{
    public function testParsesTheInstalledVersionFromThePlatformName(): void
    {
        self::assertSame('4.85.0', DockerDesktopChecker::parseInstalledVersion('Docker Desktop 4.85.0 (235549)'));
        self::assertNull(DockerDesktopChecker::parseInstalledVersion(''), 'a plain engine reports no platform name');
        self::assertNull(DockerDesktopChecker::parseInstalledVersion('Docker Engine - Community'));
    }

    public function testPicksTheUpdateFeedForTheHostFromTheVmKernel(): void
    {
        self::assertSame('https://desktop.docker.com/win/main/amd64/appcast.json', DockerDesktopChecker::feedUrlFor('6.6.87.2-microsoft-standard-WSL2', 'amd64'));
        self::assertSame('https://desktop.docker.com/win/main/arm64/appcast.json', DockerDesktopChecker::feedUrlFor('6.6.87.2-microsoft-standard-WSL2', 'arm64'));
        self::assertSame('https://desktop.docker.com/mac/main/arm64/appcast.json', DockerDesktopChecker::feedUrlFor('6.10.14-linuxkit', 'aarch64'));
        self::assertNull(DockerDesktopChecker::feedUrlFor('6.8.0-generic', 'amd64'), 'a bare Linux engine has no Docker Desktop feed');
    }

    public function testTakesTheHighestReleaseOfTheFeedWhateverItsPosition(): void
    {
        $feed = DockerDesktopChecker::parseFeed($this->feed(
            ['AppVersion' => '4.101.0', 'BuildNumber' => '247714', 'Date' => '2026-11-30T14:13:22Z', 'Visibility' => '100'],
            ['AppVersion' => '4.102.0', 'BuildNumber' => '247973', 'Date' => '2026-12-07T10:54:06Z', 'Visibility' => '99'],
            ['AppVersion' => '4.103.0', 'Visibility' => '0'],
        ));

        self::assertSame(['version' => '4.102.0', 'build' => '247973', 'date' => '2026-12-07', 'url' => null, 'bytes' => null], $feed);
    }

    public function testTakesTheInstallerNotThePackageForAdministrators(): void
    {
        $feed = DockerDesktopChecker::parseFeed($this->feed(['AppVersion' => '4.102.0', 'Artifacts' => [
            ['Type' => 'msi', 'URL' => 'https://desktop.docker.com/win/main/amd64/247973/DockerDesktop.msi', 'Length' => '9'],
            ['Type' => 'exe', 'URL' => 'https://desktop.docker.com/win/main/amd64/247973/Docker Desktop Installer.exe', 'Length' => '603889584'],
        ]]));

        self::assertSame('https://desktop.docker.com/win/main/amd64/247973/Docker%20Desktop%20Installer.exe', $feed['url']);
        self::assertSame(603889584, $feed['bytes']);
    }

    public function testNeverOffersADownloadFromAnotherHost(): void
    {
        $feed = DockerDesktopChecker::parseFeed($this->feed(['AppVersion' => '4.97.0', 'Artifacts' => [['Type' => 'exe', 'URL' => 'https://evil.example/x.exe', 'Length' => '5']]]));

        self::assertNull($feed['url']);
        self::assertNull($feed['bytes']);
    }

    public function testRejectsAFeedWithoutAUsableEntry(): void
    {
        self::assertNull(DockerDesktopChecker::parseFeed('{"Items":[]}'));
        self::assertNull(DockerDesktopChecker::parseFeed($this->feed(['AppVersion' => 'soon'])));
        self::assertNull(DockerDesktopChecker::parseFeed('<rss></rss>'));
        self::assertNull(DockerDesktopChecker::parseFeed(''));
    }

    /**
     * @param array<string, mixed> ...$items
     */
    private function feed(array ...$items): string
    {
        return json_encode(['Version' => '1.0', 'Items' => $items], JSON_THROW_ON_ERROR);
    }

    public function testChecksTheRealInstallationAgainstDockersFeed(): void
    {
        if (!file_exists('/var/run/docker.sock')) {
            self::markTestSkipped('requires a live Docker socket');
        }

        $status = (new DockerDesktopChecker(new DockerClient()))->check();

        self::assertNotSame('', $status->engineVersion);
        if (!$status->isDesktop) {
            self::assertFalse($status->updateAvailable);
            self::assertNotNull($status->note, 'a plain engine explains why nothing was compared');

            return;
        }

        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', (string) $status->installedVersion);
        if ($status->latestVersion === null) {
            self::markTestSkipped('update feed not reachable from here: ' . $status->note);
        }
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $status->latestVersion);
        self::assertSame(
            version_compare($status->latestVersion, (string) $status->installedVersion, '>'),
            $status->updateAvailable,
        );
    }
}
