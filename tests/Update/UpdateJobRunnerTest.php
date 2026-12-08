<?php

declare(strict_types=1);

namespace App\Tests\Update;

use App\Backup\BackupService;
use App\Config\Config;
use App\Config\ContainerPolicy;
use App\Docker\DockerClient;
use App\Docker\ImagePuller;
use App\Registry\RegistryClient;
use App\Restore\ContainerConfigTranslator;
use App\Restore\RestoreService;
use App\Status\StatusRepository;
use App\Status\StatusService;
use App\Storage\Database;
use App\Tests\Support\CreatesStaleContainers;
use App\Update\RestartExecutor;
use App\Update\UpdateChecker;
use App\Update\UpdateJobRunner;
use App\Update\UpdateJobStore;
use App\Update\UpdateRunner;
use PHPUnit\Framework\TestCase;

final class UpdateJobRunnerTest extends TestCase
{
    use CreatesStaleContainers;

    private const BACKUP_PATH = '/backups';
    private const VOLUME_NAME = 'stackwart-backups-test';

    private DockerClient $docker;
    private UpdateJobStore $store;
    private StatusRepository $statusRepository;
    private UpdateJobRunner $runner;
    private string $jobDir;

    /** @var string[] */
    private array $containerIdsToCleanup = [];

    /** @var string[] */
    private array $allowedNames = [];

    protected function setUp(): void
    {
        if (!file_exists('/var/run/docker.sock')) {
            self::markTestSkipped('requires a live Docker socket');
        }
        if (!is_dir(self::BACKUP_PATH)) {
            self::markTestSkipped('expected the "' . self::VOLUME_NAME . '" volume mounted at ' . self::BACKUP_PATH);
        }

        $registry = new RegistryClient();
        try {
            $registry->topDigest(\App\Registry\ImageReference::parse('alpine:3'));
        } catch (\Throwable $e) {
            self::markTestSkipped('registry not reachable: ' . $e->getMessage());
        }

        $this->docker = new DockerClient();
        $db = new Database(':memory:');
        $this->jobDir = sys_get_temp_dir() . '/job-runner-test-' . bin2hex(random_bytes(4));
        $this->store = new UpdateJobStore($this->jobDir);
        $this->statusRepository = new StatusRepository($db);

        $config = new Config(
            checkIntervalSeconds: 86400,
            notifyChannels: [],
            backupEnabled: true,
            backupPath: self::BACKUP_PATH,
            backupVolumeName: self::VOLUME_NAME,
            backupRetentionDays: 14,
            backupDbHooks: [],
            containerPolicies: [],
            ollamaEnabled: false,
            ollamaHost: 'http://localhost:11434',
            ollamaModels: [],
            ollamaCheckIntervalSeconds: 604800,
            defaultPolicy: ContainerPolicy::Monitor,
        );

        $translator = new ContainerConfigTranslator();
        $puller = new ImagePuller($this->docker, $registry, sys_get_temp_dir() . '/image-dl-test');
        $checker = new UpdateChecker($this->docker, $registry);
        $backup = new BackupService($this->docker, $db, self::BACKUP_PATH, self::VOLUME_NAME, 14);
        $restore = new RestoreService($this->docker, $db, $translator, self::BACKUP_PATH, self::VOLUME_NAME);
        $executor = new RestartExecutor($this->docker, $backup, $restore, $translator, $puller, healthTimeoutSeconds: 20, stabilitySeconds: 2);
        $status = new StatusService(
            $this->docker,
            new UpdateRunner($checker, $config, $puller),
            $config,
            $this->statusRepository,
            null,
            fn (string $name): bool => in_array($name, $this->allowedNames, true),
        );

        $this->runner = new UpdateJobRunner($checker, $executor, $this->store, $status);
    }

    protected function tearDown(): void
    {
        foreach ($this->containerIdsToCleanup as $id) {
            try {
                $this->docker->removeContainer($id);
            } catch (\Throwable) {
            }
        }
        foreach (glob($this->jobDir . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->jobDir)) {
            rmdir($this->jobDir);
        }
    }

    public function testUpdatesWhatMayBeUpdatedAndSkipsWhatMayNotAndReportsEach(): void
    {
        $free = $this->createStaleContainer();
        $managed = $this->createStaleContainer(['com.docker.compose.project' => 'some-stack']);
        $this->allowedNames = [$free, $managed];
        $originalId = $this->docker->inspectContainer($free)['Id'];
        $managedId = $this->docker->inspectContainer($managed)['Id'];

        $job = $this->store->create([$free, $managed, 'no-such-container']);
        $this->runner->run($job['id']);

        $finished = $this->store->latest();
        self::assertSame('finished', $finished['status']);
        self::assertNotNull($finished['finishedAt']);

        $items = array_column($finished['items'], null, 'name');

        self::assertSame('updated', $items[$free]['state'], (string) ($items[$free]['message'] ?? ''));
        $recreated = $this->docker->inspectContainer($free);
        $this->containerIdsToCleanup[] = $recreated['Id'];
        self::assertNotSame($originalId, $recreated['Id']);
        self::assertTrue($recreated['State']['Running']);
        self::assertArrayHasKey('weight', $items[$free], 'the overall bar needs it for a finished container too');
        self::assertArrayNotHasKey('step', $items[$free], 'a finished container no longer stands at a station');

        // a manual click is consent, but not to something that would be silently undone by `compose up`
        self::assertSame('skipped', $items[$managed]['state']);
        self::assertStringContainsString('Compose', $items[$managed]['message']);
        self::assertSame($managedId, $this->docker->inspectContainer($managed)['Id'], 'the Compose-managed container must be untouched');

        self::assertSame('failed', $items['no-such-container']['state']);
    }

    public function testRefreshesTheStoredStatusAfterwardsSoThePageShowsTheNewState(): void
    {
        $name = $this->createStaleContainer();
        $this->allowedNames = [$name];

        $job = $this->store->create([$name]);
        $this->runner->run($job['id']);
        $this->containerIdsToCleanup[] = $this->docker->inspectContainer($name)['Id'];

        $stored = $this->statusRepository->loadContainers()['statuses'];
        self::assertCount(1, $stored);
        self::assertFalse($stored[0]->updateAvailable, 'after the update the stored result must no longer offer it');
    }

    public function testAnUpdateThatIsAlreadyDoneIsNotAppliedTwice(): void
    {
        // the dashboard's list can be hours old: the container is checked AGAIN right before it is touched
        $this->docker->pullImage('alpine:3');
        $name = 'current-test-' . bin2hex(random_bytes(4));
        $id = $this->docker->createContainer(['Image' => 'alpine:3', 'Cmd' => ['sleep', '300']], $name);
        $this->containerIdsToCleanup[] = $id;
        $this->docker->startContainer($id);
        $this->allowedNames = [$name];

        $job = $this->store->create([$name]);
        $this->runner->run($job['id']);

        $item = $this->store->latest()['items'][0];
        self::assertSame('skipped', $item['state']);
        self::assertSame($id, $this->docker->inspectContainer($name)['Id'], 'nothing to update, so nothing was recreated');
    }
}
