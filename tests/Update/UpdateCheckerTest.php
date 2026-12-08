<?php

declare(strict_types=1);

namespace App\Tests\Update;

use App\Docker\DockerClient;
use App\Registry\ImageReference;
use App\Registry\RegistryClient;
use App\Update\UpdateChecker;
use App\Update\UpdateStatus;
use PHPUnit\Framework\TestCase;

final class UpdateCheckerTest extends TestCase
{
    private DockerClient $docker;
    private UpdateChecker $checker;

    /** @var string[] */
    private array $containerIdsToCleanup = [];

    protected function setUp(): void
    {
        if (!file_exists('/var/run/docker.sock')) {
            self::markTestSkipped('requires a live Docker socket (run inside a container with it mounted)');
        }

        $registry = new RegistryClient();
        try {
            $registry->topDigest(ImageReference::parse('alpine:3'));
        } catch (\Throwable $e) {
            self::markTestSkipped('registry not reachable: ' . $e->getMessage());
        }

        $this->docker = new DockerClient();
        $this->checker = new UpdateChecker($this->docker, $registry);
    }

    protected function tearDown(): void
    {
        foreach ($this->containerIdsToCleanup as $id) {
            try {
                $this->docker->removeContainer($id);
            } catch (\Throwable) {
            }
        }
    }

    public function testReportsUpToDateWhenImageUnchanged(): void
    {
        $this->docker->pullImage('alpine:3');
        $name = $this->startContainer('alpine:3');

        $result = $this->checker->check($name);

        self::assertSame(UpdateStatus::UpToDate, $result->status);
        self::assertFalse($result->updateAvailable);
        self::assertNotNull($result->remoteDigest);
    }

    public function testReportsUpdateAvailableWhenLocalImageIsStale(): void
    {
        // Locally retag an older real alpine release onto the *real* tag
        // "alpine:3.19.1" (tagging is purely local metadata) so the
        // container runs something that is not what the registry's
        // "alpine:3.19.1" points at. Nothing is pulled by check() itself.
        $this->docker->pullImage('alpine:3.18.6');
        $this->docker->pullImage('alpine:3.19.1');
        $staleImageId = $this->docker->inspectImage('alpine:3.18.6')['Id'];
        $this->docker->tagImage('alpine:3.18.6', 'alpine', '3.19.1');

        $name = $this->startContainer('alpine:3.19.1');

        $result = $this->checker->check($name);

        self::assertSame(UpdateStatus::UpdateAvailable, $result->status);
        self::assertTrue($result->updateAvailable);
        self::assertSame($staleImageId, $result->oldImageId);
        self::assertNotNull($result->remoteDigest);

        // restore the real tag so other tests aren't affected by the retag
        $this->docker->pullImage('alpine:3.19.1');
    }

    public function testDigestPinnedImageIsReportedAsPinnedWithoutAnyRegistryCall(): void
    {
        $this->docker->pullImage('alpine:3');
        $repoDigest = $this->docker->inspectImage('alpine:3')['RepoDigests'][0];
        $name = $this->startContainer($repoDigest);

        $result = $this->checker->check($name);

        self::assertSame(UpdateStatus::Pinned, $result->status);
        self::assertFalse($result->updateAvailable);
    }

    public function testContainerBehindAMovedTagStaysVisibleAsOutdatedInsteadOfBecomingUncheckable(): void
    {
        // Found during the live test: once a later pull moved a tag, the
        // containers still running the old image (now untagged, with no
        // digest left to compare) flipped from "update available" to "not
        // checkable" and the pending update vanished - exactly what a
        // pull-only policy would cause on every run.
        $this->docker->pullImage('alpine:3.18.6');
        $this->docker->pullImage('alpine:3.19.1');
        $name = $this->startContainer('alpine:3.18.6');

        // what a later pull does: the tag now points at a different image
        $this->docker->tagImage('alpine:3.19.1', 'alpine', '3.18.6');

        try {
            $result = $this->checker->check($name);

            self::assertSame(UpdateStatus::UpdateAvailable, $result->status);
            self::assertStringContainsString('neueren Stand', (string) $result->detail);
        } finally {
            $this->docker->removeContainer($this->docker->inspectContainer($name)['Id']);
            $this->docker->pullImage('alpine:3.18.6'); // put the real tag back
        }
    }

    public function testImageUnknownToAnyRegistryIsNotCheckableRatherThanAnError(): void
    {
        // locally built / private images are everywhere; a red error row for
        // each of them would be noise
        $this->docker->ensureImage('alpine:3');
        $base = $this->docker->createContainer(['Image' => 'alpine:3', 'Cmd' => ['true']]);
        $this->containerIdsToCleanup[] = $base;
        $imageId = $this->docker->commitContainer($base, 'stackwart-test/local-only', 'v1');
        $name = $this->startContainer('stackwart-test/local-only:v1');

        try {
            $result = $this->checker->check($name);

            self::assertSame(UpdateStatus::NotCheckable, $result->status);
            self::assertStringContainsString('Registry kennt das Image nicht', (string) $result->detail);
        } finally {
            $this->docker->removeContainer($this->docker->inspectContainer($name)['Id']);
            $this->docker->removeImage($imageId, force: true);
        }
    }

    public function testRecognisesTheContainerItRunsIn(): void
    {
        $hostname = (string) gethostname();
        try {
            $this->docker->inspectContainer($hostname);
        } catch (\Throwable) {
            self::markTestSkipped('not running inside a container (hostname is not a container ID)');
        }

        // replacing the container the updater itself runs in would kill it mid-update
        self::assertTrue($this->checker->check($hostname)->isSelf);

        $this->docker->pullImage('alpine:3');
        $other = $this->startContainer('alpine:3');
        self::assertFalse($this->checker->check($other)->isSelf);
    }

    public function testContainersSharingTheToolsStorageCountAsTheTool(): void
    {
        // The dashboard and the scheduler are two containers over the same
        // code and volumes. An update run lives in one of them, so it must
        // not replace the other either (found while building the update plan:
        // "update all" offered to restart the dashboard from inside it).
        $hostname = (string) gethostname();
        try {
            $own = $this->docker->inspectContainer($hostname);
        } catch (\Throwable) {
            self::markTestSkipped('not running inside a container (hostname is not a container ID)');
        }

        $volume = null;
        foreach ($own['Mounts'] ?? [] as $mount) {
            if (($mount['Type'] ?? '') === 'volume' && !str_ends_with((string) $mount['Destination'], '.sock')) {
                $volume = $mount['Name'];
                break;
            }
        }
        if ($volume === null) {
            self::markTestSkipped('this container has no named volume to share');
        }

        $this->docker->pullImage('alpine:3');
        $sharing = 'update-checker-test-' . bin2hex(random_bytes(4));
        $this->containerIdsToCleanup[] = $this->docker->createContainer([
            'Image' => 'alpine:3',
            'Cmd' => ['sleep', '60'],
            'HostConfig' => ['Binds' => ["{$volume}:/shared"]],
        ], $sharing);
        $this->docker->startContainer($sharing);

        self::assertTrue($this->checker->check($sharing)->isSelf);
    }

    public function testComposeProjectLabelIsReported(): void
    {
        $this->docker->pullImage('alpine:3');
        $name = $this->startContainer('alpine:3', ['com.docker.compose.project' => 'some-stack']);

        $result = $this->checker->check($name);

        self::assertSame('some-stack', $result->composeProject);
    }

    /**
     * @param array<string, string> $labels
     */
    private function startContainer(string $image, array $labels = []): string
    {
        $name = 'update-checker-test-' . bin2hex(random_bytes(4));
        $payload = ['Image' => $image, 'Cmd' => ['sleep', '60']];
        if ($labels !== []) {
            $payload['Labels'] = $labels;
        }
        $id = $this->docker->createContainer($payload, $name);
        $this->containerIdsToCleanup[] = $id;
        $this->docker->startContainer($id);

        return $name;
    }
}
