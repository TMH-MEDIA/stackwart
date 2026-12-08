<?php

declare(strict_types=1);

namespace App\Tests\Update;

use App\Backup\BackupService;
use App\Docker\DockerClient;
use App\Docker\ImagePuller;
use App\Registry\RegistryClient;
use App\Restore\ContainerConfigTranslator;
use App\Restore\RestoreService;
use App\Storage\Database;
use App\Update\RestartExecutor;
use App\Update\UpdateException;
use PHPUnit\Framework\TestCase;

final class RestartExecutorTest extends TestCase
{
    private const BACKUP_PATH = '/backups';
    private const VOLUME_NAME = 'stackwart-backups-test';

    private DockerClient $docker;
    private RestartExecutor $executor;

    private string $containerName;
    private string $volumeName;

    /** @var string[] */
    private array $containerIdsToCleanup = [];

    protected function setUp(): void
    {
        if (!file_exists('/var/run/docker.sock')) {
            self::markTestSkipped('requires a live Docker socket (run inside a container with it and a "' . self::VOLUME_NAME . '" volume mounted at ' . self::BACKUP_PATH . ')');
        }
        if (!is_dir(self::BACKUP_PATH)) {
            self::markTestSkipped('expected the "' . self::VOLUME_NAME . '" volume mounted at ' . self::BACKUP_PATH);
        }

        $this->docker = new DockerClient();
        $db = new Database(tempnam(sys_get_temp_dir(), 'updates-') . '.db');
        $backup = new BackupService($this->docker, $db, self::BACKUP_PATH, self::VOLUME_NAME, retentionDays: 14);
        $translator = new ContainerConfigTranslator();
        $restore = new RestoreService($this->docker, $db, $translator, self::BACKUP_PATH, self::VOLUME_NAME);
        $puller = new ImagePuller($this->docker, new RegistryClient(), sys_get_temp_dir() . '/image-dl-test');
        $this->executor = new RestartExecutor($this->docker, $backup, $restore, $translator, $puller, healthTimeoutSeconds: 20, stabilitySeconds: 2);

        $suffix = bin2hex(random_bytes(4));
        $this->containerName = 'restart-executor-test-' . $suffix;
        $this->volumeName = 'restart-executor-test-vol-' . $suffix;
    }

    protected function tearDown(): void
    {
        foreach ($this->containerIdsToCleanup as $id) {
            try {
                $this->docker->removeContainer($id);
            } catch (\Throwable) {
            }
        }
        try {
            $this->docker->removeVolume($this->volumeName);
        } catch (\Throwable) {
        }
    }

    public function testRecreatesWithNewImagePreservingConfigAndData(): void
    {
        $this->docker->pullImage('alpine:3.18.6');
        $originalId = $this->startOriginal('alpine:3.18.6');

        $result = $this->executor->recreateWithNewImage($this->containerName, 'alpine:3.19.1');
        $this->containerIdsToCleanup[] = $result->containerId;

        self::assertFalse($result->rolledBack);
        self::assertNotSame($originalId, $result->containerId);

        $recreated = $this->docker->inspectContainer($result->containerId);
        self::assertTrue($recreated['State']['Running']);
        self::assertSame('alpine:3.19.1', $recreated['Config']['Image']);
        self::assertContains('FOO=bar123', $recreated['Config']['Env']);
        self::assertSame('restart-executor', $recreated['Config']['Labels']['test']);
        self::assertSame('original-data', $this->readFileFromVolume($this->volumeName, '/data/marker.txt'));

        // old container is gone
        $this->expectExceptionMessageMatches('/404/');
        $this->docker->inspectContainer($originalId);
    }

    public function testFailedImageDownloadLeavesRunningContainerUntouched(): void
    {
        $this->docker->ensureImage('alpine:3');
        $originalId = $this->startOriginal('alpine:3');

        try {
            $this->executor->recreateWithNewImage($this->containerName, 'alpine:this-tag-does-not-exist-12345');
            self::fail('expected an UpdateException');
        } catch (UpdateException $e) {
            self::assertStringContainsString('unverändert', $e->getMessage());
        }

        // pulled BEFORE stopping anything: the original is still the same, running container
        $stillThere = $this->docker->inspectContainer($this->containerName);
        self::assertSame($originalId, $stillThere['Id']);
        self::assertTrue($stillThere['State']['Running']);
    }

    public function testRollsBackAutomaticallyIncludingVolumeDataWhenNewContainerCannotStart(): void
    {
        $this->docker->ensureImage('alpine:3');
        $originalId = $this->startOriginal('alpine:3');

        // hello-world has no shell, so the carried-over `sh -c ...` command
        // can't start there: the image downloads fine, the container is
        // created, and then starting it fails - the real "bad update" case.
        $result = $this->executor->recreateWithNewImage($this->containerName, 'hello-world:latest');
        $this->containerIdsToCleanup[] = $result->containerId;

        self::assertTrue($result->rolledBack);
        self::assertNotNull($result->error);
        self::assertNotSame($originalId, $result->containerId, 'rollback recreates the container from the backup');

        $restored = $this->docker->inspectContainer($result->containerId);
        self::assertTrue($restored['State']['Running']);
        self::assertSame('alpine:3', $restored['Config']['Image']);
        self::assertContains('FOO=bar123', $restored['Config']['Env']);
        self::assertSame('original-data', $this->readFileFromVolume($this->volumeName, '/data/marker.txt'));
    }

    public function testRollbackBringsBackTheOldImageEvenWhenTheTagNowPointsAtTheFailingOne(): void
    {
        // The case that matters in practice: a floating tag (latest, main,
        // ...) is updated in place. After the pull, "the tag" IS the new
        // image - so a rollback that simply recreated from the tag would
        // restart the very image that just failed. (The tests above only
        // switched to a *different* tag and missed this.)
        $this->docker->pullImage('alpine:3.18.6');
        $this->docker->pullImage('alpine:3.19.1');
        // "what this container has been running as alpine:3.19.1 for a while"
        $this->docker->tagImage('alpine:3.18.6', 'alpine', '3.19.1');
        $oldImageId = $this->docker->inspectImage('alpine:3.19.1')['Id'];

        // runs on the 3.18.x image, exits straight away on any other release
        $originalId = $this->docker->createContainer([
            'Image' => 'alpine:3.19.1',
            'Cmd' => ['sh', '-c', 'grep -q "VERSION_ID=3.18" /etc/os-release && sleep 300'],
        ], $this->containerName);
        $this->containerIdsToCleanup[] = $originalId;
        $this->docker->startContainer($originalId);
        usleep(700_000);
        self::assertTrue($this->docker->inspectContainer($originalId)['State']['Running'], 'precondition: original runs');

        try {
            // pulling "alpine:3.19.1" now moves the tag to the real 3.19.1,
            // which makes the carried-over command exit immediately
            $result = $this->executor->recreateWithNewImage($this->containerName, 'alpine:3.19.1');
            $this->containerIdsToCleanup[] = $result->containerId;

            self::assertTrue($result->rolledBack);

            $restored = $this->docker->inspectContainer($result->containerId);
            self::assertTrue($restored['State']['Running'], 'rollback must bring back a container that actually runs');
            self::assertSame($oldImageId, $restored['Image'], 'rollback must use the old image, not whatever the tag points at now');
            self::assertSame('alpine:3.19.1', $restored['Config']['Labels'][ContainerConfigTranslator::ORIGINAL_IMAGE_LABEL]);
        } finally {
            $this->docker->pullImage('alpine:3.19.1'); // put the real tag back for other tests
        }
    }

    private function startOriginal(string $image): string
    {
        $id = $this->docker->createContainer([
            'Image' => $image,
            'Cmd' => ['sh', '-c', 'mkdir -p /data && echo original-data > /data/marker.txt && sleep 300'],
            'Env' => ['FOO=bar123'],
            'Labels' => ['test' => 'restart-executor'],
            'HostConfig' => ['Binds' => ["{$this->volumeName}:/data"]],
        ], $this->containerName);
        $this->containerIdsToCleanup[] = $id;
        $this->docker->startContainer($id);
        usleep(700_000); // let the entrypoint write the marker file before we back it up

        return $id;
    }

    private function readFileFromVolume(string $volumeName, string $path): string
    {
        $this->docker->ensureImage('alpine:3');
        $readerId = $this->docker->createContainer([
            'Image' => 'alpine:3',
            'Cmd' => ['cat', $path],
            'Tty' => true,
            'HostConfig' => ['Binds' => ["{$volumeName}:" . dirname($path)]],
        ]);

        try {
            $this->docker->startContainer($readerId);
            $this->docker->waitContainer($readerId, timeoutSeconds: 30);

            return trim($this->docker->containerLogs($readerId));
        } finally {
            $this->docker->removeContainer($readerId);
        }
    }
}
