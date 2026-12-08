<?php

declare(strict_types=1);

namespace App\Tests\SelfUpdate;

use App\Docker\DockerClient;
use App\Docker\ImagePuller;
use App\Registry\RegistryClient;
use App\SelfUpdate\Installation;
use App\SelfUpdate\ReleaseSource;
use App\SelfUpdate\SelfUpdateException;
use App\SelfUpdate\SelfUpdater;
use App\SelfUpdate\ToolVersion;
use PHPUnit\Framework\TestCase;

final class SelfUpdateTest extends TestCase
{
    public function testTheNewestReleaseIsPickedByNumberAndPreviewsAreIgnored(): void
    {
        $source = new ReleaseSource(static fn (): string => '[{"name":"v0.2.0"},{"name":"v0.10.1"},{"name":"v0.9.9"},{"name":"v1.0.0-rc1"},{"name":"nightly"}]');

        self::assertSame('0.10.1', $source->latest());
        self::assertNull((new ReleaseSource(static fn (): string => '[]'))->latest());
    }

    public function testAnUnreadableAnswerIsAnErrorNotAnEmptyList(): void
    {
        $this->expectException(SelfUpdateException::class);

        (new ReleaseSource(static fn (): string => '<html>rate limited</html>'))->latest();
    }

    public function testOnlyACompressedArchiveIsAcceptedAsAPackage(): void
    {
        $target = sys_get_temp_dir() . '/package-' . bin2hex(random_bytes(4));
        $asked = '';
        $source = new ReleaseSource(static function (string $url) use (&$asked): string {
            $asked = $url;

            return '<html>Not Found</html>';
        }, archiveUrl: 'https://example.test/tags/');

        try {
            $source->download('0.2.0', $target);
            self::fail('a web page is not a package');
        } catch (SelfUpdateException) {
            self::assertSame('https://example.test/tags/v0.2.0', $asked);
            self::assertFileDoesNotExist($target);
        }
    }

    public function testOnlyAHigherVersionCountsAsNew(): void
    {
        self::assertTrue(ToolVersion::isNewer('99.0.0'));
        self::assertFalse(ToolVersion::isNewer(ToolVersion::CURRENT));
        self::assertFalse(ToolVersion::isNewer('0.1.0'), 'never go back');
        self::assertFalse(ToolVersion::isNewer('99.0.0; rm -rf /'));
        self::assertFalse(ToolVersion::isNewer(null));
    }

    public function testTheHelperSeesWindowsFoldersWhereDockerDesktopOffersThem(): void
    {
        self::assertSame('/run/desktop/mnt/host/c/Users/Alice/stackwart', Installation::helperPath('C:\\Users\\Alice\\stackwart'));
        self::assertSame('/run/desktop/mnt/host/c/srv/tools', Installation::helperPath('c:/srv/tools/'));
        // what Compose records after the helper itself started the containers
        self::assertSame('/run/desktop/mnt/host/c/srv', Installation::helperPath('/run/desktop/mnt/host/c/srv'));
        self::assertSame('/srv/stackwart', Installation::helperPath('/srv/stackwart/'));
    }

    public function testANetworkFolderIsRefused(): void
    {
        $this->expectException(SelfUpdateException::class);

        Installation::helperPath('\\\\server\\share\\stackwart');
    }

    public function testEverythingNeededIsReadFromTheOwnContainer(): void
    {
        $found = Installation::fromInspect($this->inspect());

        self::assertSame('C:\\srv\\stackwart', $found->hostDir);
        self::assertSame('/run/desktop/mnt/host/c/srv/stackwart', $found->helperDir);
        self::assertSame('stackwart', $found->project);
        self::assertSame([
            '/run/desktop/mnt/host/c/srv/stackwart/docker-compose.example.yml',
            '/run/desktop/mnt/host/c/srv/stackwart/docker-compose.stack.yml',
        ], $found->composeFiles, 'an added stack folder stays added');
        self::assertSame('stackwart:local', $found->image);
        self::assertSame('stackwart-data', $found->dataSource);
        self::assertSame('stackwart-dashboard', $found->dashboard);
        self::assertSame('stackwart-scheduler', $found->scheduler);
    }

    public function testWithoutComposeThereIsNoSelfUpdate(): void
    {
        $inspect = $this->inspect();
        $inspect['Config']['Labels'] = [];

        $this->expectException(SelfUpdateException::class);
        Installation::fromInspect($inspect);
    }

    public function testAComposeFileSomewhereElseIsNotGuessedAt(): void
    {
        $inspect = $this->inspect();
        $inspect['Config']['Labels']['com.docker.compose.project.config_files'] = 'C:\\stack\\compose.yml';

        $this->expectException(SelfUpdateException::class);
        Installation::fromInspect($inspect);
    }

    public function testAnImageThatWasNotBuiltHereIsLeftAlone(): void
    {
        $inspect = $this->inspect();
        $inspect['Config']['Image'] = 'ghcr.io/example/stackwart:1';

        $this->expectException(SelfUpdateException::class);
        Installation::fromInspect($inspect);
    }

    public function testAFinishedUpdateIsShownUntilDismissed(): void
    {
        $data = $this->statusFile('ok', time());
        $updater = $this->updater($data);

        self::assertSame('ok', $updater->status()['state'] ?? null);
        self::assertFalse($updater->isRunning());
        $updater->dismiss();
        self::assertNull($updater->status());
    }

    public function testASilentUpdateIsEventuallyCalledFailedAndARunningOneCannotBeDismissed(): void
    {
        $running = $this->updater($this->statusFile('running', time()));
        $running->dismiss();
        self::assertTrue($running->isRunning());

        $silent = $this->updater($this->statusFile('running', time() - 3600));
        self::assertSame('failed', $silent->status()['state'] ?? null);
    }

    public function testNothingStartsWithoutANewerVersion(): void
    {
        $updater = $this->updater($this->statusFile('ok', time()));

        $this->expectException(SelfUpdateException::class);
        $updater->start(ToolVersion::CURRENT);
    }

    private function updater(string $dataDir): SelfUpdater
    {
        // no Docker behind this socket: the cases here must be decided without it
        $docker = new DockerClient('unix:///nonexistent.sock');

        return new SelfUpdater($docker, new ImagePuller($docker, new RegistryClient(1), $dataDir), new ReleaseSource(static fn (): string => ''), $dataDir, 'self');
    }

    private function statusFile(string $state, int $at): string
    {
        $data = sys_get_temp_dir() . '/self-update-' . bin2hex(random_bytes(4));
        mkdir($data . '/self-update', 0o700, true);
        file_put_contents($data . '/self-update/status.json', json_encode(['state' => $state, 'version' => '9.9.9', 'message' => 'x', 'at' => $at]));

        return $data;
    }

    public function testTheScriptKeepsUnixLineEndings(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/src/SelfUpdate/self-update.sh');

        self::assertStringNotContainsString("\r", $script, 'sh in the helper cannot run CRLF');
    }

    /**
     * @return array<string, mixed>
     */
    private function inspect(): array
    {
        return [
            'Name' => '/stackwart-dashboard',
            'Config' => [
                'Image' => 'stackwart:local',
                'Labels' => [
                    'com.docker.compose.project' => 'stackwart',
                    'com.docker.compose.project.working_dir' => 'C:\\srv\\stackwart',
                    'com.docker.compose.project.config_files' => 'C:\\srv\\stackwart\\docker-compose.example.yml,C:\\srv\\stackwart\\docker-compose.stack.yml',
                ],
            ],
            'Mounts' => [
                ['Type' => 'bind', 'Source' => '/var/run/docker.sock', 'Destination' => '/var/run/docker.sock'],
                ['Type' => 'volume', 'Name' => 'stackwart-data', 'Source' => '/var/lib/docker/volumes/stackwart-data/_data', 'Destination' => '/data'],
            ],
        ];
    }
}
