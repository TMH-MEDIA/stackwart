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
        self::assertSame('https://desktop.docker.com/win/main/amd64/appcast.xml', DockerDesktopChecker::feedUrlFor('6.6.87.2-microsoft-standard-WSL2', 'amd64'));
        self::assertSame('https://desktop.docker.com/win/main/arm64/appcast.xml', DockerDesktopChecker::feedUrlFor('6.6.87.2-microsoft-standard-WSL2', 'arm64'));
        self::assertSame('https://desktop.docker.com/mac/main/arm64/appcast.xml', DockerDesktopChecker::feedUrlFor('6.10.14-linuxkit', 'aarch64'));
        self::assertNull(DockerDesktopChecker::feedUrlFor('6.8.0-generic', 'amd64'), 'a bare Linux engine has no Docker Desktop feed');
    }

    public function testReadsTheNewestEntryOfTheSparkleFeed(): void
    {
        $xml = <<<XML
        <rss version="2.0" xmlns:sparkle="http://www.andymatuschak.org/xml-namespaces/sparkle"><channel>
          <title>Docker for Win</title>
          <item>
            <title>Version 4.94.0 (241994)</title>
            <pubDate>2026-10-05T08:17:05Z</pubDate>
            <enclosure url="https://example/Installer.exe" sparkle:shortVersionString="4.94.0"/>
          </item>
          <item>
            <title>Version 4.93.1 (240000)</title>
            <pubDate>2026-09-20T08:00:00Z</pubDate>
          </item>
        </channel></rss>
        XML;

        // "https://example/..." is not Docker's own host, so no download link is taken from it
        self::assertSame(['version' => '4.94.0', 'build' => '241994', 'date' => '2026-10-05', 'url' => null, 'bytes' => null], DockerDesktopChecker::parseFeed($xml));
    }

    public function testTakesTheFullInstallerFromTheFeedNotADeltaUpdater(): void
    {
        $xml = <<<XML
        <rss xmlns:sparkle="http://www.andymatuschak.org/xml-namespaces/sparkle"><channel>
          <item>
            <title>Version 4.97.0 (244584)</title>
            <pubDate>2026-10-26T10:52:53Z</pubDate>
            <enclosure url="https://desktop.docker.com/win/main/amd64/244584/Docker Desktop Installer.exe" sparkle:version="244584" length="620496816" type="application/octet-stream"></enclosure>
            <sparkle:deltas>
              <enclosure url="https://desktop.docker.com/win/main/amd64/244584/Docker Desktop Updater-244472.exe" length="45614512"></enclosure>
            </sparkle:deltas>
          </item>
        </channel></rss>
        XML;

        $feed = DockerDesktopChecker::parseFeed($xml);

        self::assertSame('https://desktop.docker.com/win/main/amd64/244584/Docker%20Desktop%20Installer.exe', $feed['url']);
        self::assertSame(620496816, $feed['bytes']);
    }

    public function testNeverOffersADownloadFromAnotherHost(): void
    {
        $xml = '<item><title>Version 4.97.0 (1)</title><enclosure url="https://evil.example/x.exe" length="5"></enclosure></item>';

        self::assertNull(DockerDesktopChecker::parseFeed($xml)['url']);
    }

    public function testRejectsAFeedWithoutAUsableEntry(): void
    {
        self::assertNull(DockerDesktopChecker::parseFeed('<rss><channel></channel></rss>'));
        self::assertNull(DockerDesktopChecker::parseFeed('<item><title>Release notes</title></item>'));
        self::assertNull(DockerDesktopChecker::parseFeed(''));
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
