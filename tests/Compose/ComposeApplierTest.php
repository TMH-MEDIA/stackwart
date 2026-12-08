<?php

declare(strict_types=1);

namespace App\Tests\Compose;

use App\Backup\BackupService;
use App\Compose\Change;
use App\Compose\ChangeWriter;
use App\Compose\ComposeApplier;
use App\Compose\ComposePlanner;
use App\Compose\PathMapper;
use App\Docker\DockerClient;
use App\Docker\ImagePuller;
use App\Registry\RegistryClient;
use App\Restore\ContainerConfigTranslator;
use App\Restore\RestoreService;
use App\Storage\Database;
use App\Update\RestartExecutor;
use App\Update\UpdateException;
use App\Version\VersionUpdate;
use PHPUnit\Framework\TestCase;

/**
 * Applies a version update to a REAL (disposable) compose-labelled container
 * whose setup files live in a throwaway folder inside the project directory
 * (the only place this test container shares with the host).
 */
final class ComposeApplierTest extends TestCase
{
    private const BACKUP_PATH = '/backups';
    private const VOLUME_NAME = 'stackwart-backups-test';

    private DockerClient $docker;
    private ComposeApplier $applier;
    private ComposePlanner $planner;
    private string $fixture;
    private string $hostFixture;
    private string $containerName;
    private string $backupRoot;

    /** @var string[] */
    private array $containerIdsToCleanup = [];

    protected function setUp(): void
    {
        if (!file_exists('/var/run/docker.sock') || !is_dir(self::BACKUP_PATH)) {
            self::markTestSkipped('requires a live Docker socket and the "' . self::VOLUME_NAME . '" volume at ' . self::BACKUP_PATH);
        }

        $this->docker = new DockerClient();
        try {
            $own = $this->docker->inspectContainer((string) gethostname());
        } catch (\Throwable) {
            self::markTestSkipped('not running inside a container');
        }

        $hostApp = null;
        foreach ($own['Mounts'] as $mount) {
            if ($mount['Destination'] === '/app' && $mount['Type'] === 'bind') {
                $hostApp = (string) $mount['Source'];
            }
        }
        if ($hostApp === null || !is_writable('/app/tests')) {
            self::markTestSkipped('the project folder must be mounted writable at /app');
        }

        $suffix = bin2hex(random_bytes(4));
        $this->fixture = '/app/tests/.compose-fixture-' . $suffix;
        $this->hostFixture = rtrim($hostApp, '/') . '/tests/.compose-fixture-' . $suffix;
        $this->containerName = 'compose-apply-test-' . $suffix;
        $this->backupRoot = sys_get_temp_dir() . '/compose-backups-' . $suffix;

        mkdir($this->fixture . '/compose', 0777, true);
        file_put_contents($this->fixture . '/compose/docker-compose.yml', "services:\n  svc:\n    image: alpine:\${TV_VERSION:?must be set}\n");
        file_put_contents($this->fixture . '/versions.env', "# test\nTV_VERSION=\"3.18.6\"  # pinned\n");

        $db = new Database(tempnam(sys_get_temp_dir(), 'updates-') . '.db');
        $backup = new BackupService($this->docker, $db, self::BACKUP_PATH, self::VOLUME_NAME, retentionDays: 14);
        $translator = new ContainerConfigTranslator();
        $restore = new RestoreService($this->docker, $db, $translator, self::BACKUP_PATH, self::VOLUME_NAME);
        $puller = new ImagePuller($this->docker, new RegistryClient(), sys_get_temp_dir() . '/image-dl-test');
        $executor = new RestartExecutor($this->docker, $backup, $restore, $translator, $puller, healthTimeoutSeconds: 20, stabilitySeconds: 2);
        $this->applier = new ComposeApplier($executor, $restore, $puller, $this->backupRoot);
        $this->planner = new ComposePlanner(PathMapper::fromMounts($own['Mounts']));
    }

    protected function tearDown(): void
    {
        foreach ($this->containerIdsToCleanup as $id) {
            try {
                $this->docker->removeContainer($id);
            } catch (\Throwable) {
            }
        }
        foreach ([$this->fixture ?? null, $this->backupRoot ?? null] as $dir) {
            if ($dir !== null && is_dir($dir)) {
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($it as $file) {
                    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
                }
                rmdir($dir);
            }
        }
    }

    public function testApplyWritesTheVersionIntoTheFileAndRecreatesTheService(): void
    {
        $this->startComposeContainer('alpine:3.18.6');
        $plan = $this->plan('3.19.1');
        self::assertTrue($plan->canApply(), implode(' | ', $plan->blockers));
        self::assertSame('alpine:3.19.1', $plan->targetImage);

        $result = $this->applier->apply([$this->containerName => $plan]);

        self::assertTrue($result->success, implode(' | ', $result->problems));
        self::assertSame("# test\nTV_VERSION=\"3.19.1\"  # pinned\n", file_get_contents($this->fixture . '/versions.env'), 'only the value changed, quotes and comment stayed');

        $inspect = $this->docker->inspectContainer($this->containerName);
        $this->containerIdsToCleanup[] = $inspect['Id'];
        self::assertSame('alpine:3.19.1', $inspect['Config']['Image']);
        self::assertTrue($inspect['State']['Running']);
        self::assertSame('svc', $inspect['Config']['Labels']['com.docker.compose.service'], 'still belongs to the compose project');

        // a copy of the file as it was is kept
        $manifest = json_decode((string) file_get_contents($result->fileBackupDir . '/manifest.json'), true);
        self::assertCount(1, $manifest);
        self::assertStringContainsString('TV_VERSION="3.18.6"', (string) file_get_contents((string) array_key_first($manifest)));
    }

    public function testWhenOneServiceOfTheGroupFailsEverythingGoesBackToBefore(): void
    {
        // two services share TV_VERSION; the second one refuses to run on alpine 3.19 (its command exits there)
        file_put_contents($this->fixture . '/compose/docker-compose.yml', "services:\n  svc:\n    image: alpine:\${TV_VERSION}\n  svc2:\n    image: alpine:\${TV_VERSION}\n");
        $this->startComposeContainer('alpine:3.18.6');
        $second = $this->containerName . '-b';
        $this->docker->createContainer([
            'Image' => 'alpine:3.18.6',
            'Cmd' => ['sh', '-c', 'case "$(cat /etc/alpine-release)" in 3.19*) exit 1;; esac; sleep 600'],
            'Labels' => $this->labelsFor('svc2'),
        ], $second);
        $secondId = $this->docker->inspectContainer($second)['Id'];
        $this->containerIdsToCleanup[] = $secondId;
        $this->docker->startContainer($secondId);

        $plans = [
            $this->containerName => $this->plan('3.19.1'),
            $second => $this->planner->plan($this->docker->inspectContainer($second)['Config']['Labels'], new VersionUpdate('3.18.6', '3.19.1', 'minor', null, 'alpine'), static fn (string $r): string => 'x'),
        ];
        self::assertSame(['svc', 'svc2'], $plans[$this->containerName]->groupServices);

        $result = $this->applier->apply($plans);

        self::assertFalse($result->success);
        self::assertStringContainsString($second, $result->problems[0]);
        self::assertSame([], $result->manual, 'everything could be put back by the tool itself');
        self::assertStringContainsString('TV_VERSION="3.18.6"', (string) file_get_contents($this->fixture . '/versions.env'), 'the file says the old version again');

        foreach ([$this->containerName, $second] as $name) {
            $inspect = $this->docker->inspectContainer($name);
            $this->containerIdsToCleanup[] = $inspect['Id'];
            self::assertTrue($inspect['State']['Running'], "{$name} runs again");
            self::assertSame('alpine:3.18.6', $inspect['Config']['Image'], "{$name} is back on the old version");
        }
    }

    public function testAnImageThatCannotBeLoadedChangesNothingAtAll(): void
    {
        $this->startComposeContainer('alpine:3.18.6');
        $before = $this->docker->inspectContainer($this->containerName)['Id'];
        $plan = $this->plan('3.99.99-does-not-exist');

        try {
            $this->applier->apply([$this->containerName => $plan]);
            self::fail('the pull must fail');
        } catch (UpdateException $e) {
            self::assertStringContainsString('nichts verändert', $e->getMessage());
        }

        self::assertStringContainsString('3.18.6', (string) file_get_contents($this->fixture . '/versions.env'));
        self::assertSame($before, $this->docker->inspectContainer($this->containerName)['Id'], 'the container was not touched');
    }

    public function testAFileThatChangedSincePreviewBlocksTheUpdate(): void
    {
        $this->startComposeContainer('alpine:3.18.6');
        $plan = $this->plan('3.19.1');
        file_put_contents($this->fixture . '/versions.env', "TV_VERSION=\"3.17.0\"\n"); // someone edited it meanwhile

        try {
            $this->applier->apply([$this->containerName => $plan]);
            self::fail('must refuse');
        } catch (UpdateException $e) {
            self::assertStringContainsString('geändert', $e->getMessage());
        }

        self::assertSame("TV_VERSION=\"3.17.0\"\n", file_get_contents($this->fixture . '/versions.env'), 'their edit is left alone');
    }

    public function testChangeWriterRefusesAReadOnlyFileAndKeepsLineEndings(): void
    {
        $file = $this->fixture . '/crlf.env';
        file_put_contents($file, "A=1\r\nV=\"1.0\"\r\nB=2\r\n");
        $change = new Change(Change::ENV, $file, 2, 'V', '1.0', '2.0');

        self::assertNull(ChangeWriter::check($change));
        ChangeWriter::apply($change);
        self::assertSame("A=1\r\nV=\"2.0\"\r\nB=2\r\n", file_get_contents($file));

        $stale = new Change(Change::ENV, $file, 2, 'V', '1.0', '3.0');
        self::assertStringContainsString('geändert', (string) ChangeWriter::check($stale));
        self::assertStringContainsString('existiert nicht', (string) ChangeWriter::check(new Change(Change::ENV, $this->fixture . '/nope.env', 1, 'V', 'a', 'b')));
    }

    private function plan(string $newVersion): \App\Compose\ComposePlan
    {
        $labels = $this->docker->inspectContainer($this->containerName)['Config']['Labels'];

        return $this->planner->plan($labels, new VersionUpdate('3.18.6', $newVersion, 'minor', null, 'alpine'), static fn (string $ref): string => 'sha256:unused');
    }

    private function startComposeContainer(string $image): void
    {
        $this->docker->pullImage($image);
        $id = $this->docker->createContainer([
            'Image' => $image,
            'Cmd' => ['sleep', '600'],
            'Labels' => $this->labelsFor('svc'),
        ], $this->containerName);
        $this->containerIdsToCleanup[] = $id;
        $this->docker->startContainer($id);
    }

    /**
     * @return array<string, string>
     */
    private function labelsFor(string $service): array
    {
        return [
            'com.docker.compose.project' => 'compose-apply-test',
            'com.docker.compose.service' => $service,
            'com.docker.compose.project.working_dir' => $this->hostFixture . '/compose',
            'com.docker.compose.project.config_files' => $this->hostFixture . '/compose/docker-compose.yml',
        ];
    }
}
