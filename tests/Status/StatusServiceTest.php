<?php

declare(strict_types=1);

namespace App\Tests\Status;

use App\Config\Config;
use App\Config\ContainerPolicy;
use App\Docker\DockerClient;
use App\Docker\HelperContainers;
use App\Docker\ImagePuller;
use App\Registry\RegistryClient;
use App\Status\StatusRepository;
use App\Status\StatusService;
use App\Storage\Database;
use App\Tests\Support\CreatesStaleContainers;
use App\Update\UpdateChecker;
use App\Update\UpdateOutcome;
use App\Update\UpdateRunner;
use PHPUnit\Framework\TestCase;

final class StatusServiceTest extends TestCase
{
    use CreatesStaleContainers;

    private DockerClient $docker;
    private StatusRepository $repository;
    private Config $config;
    private RegistryClient $registry;

    /** @var string[] */
    private array $containerIdsToCleanup = [];

    protected function setUp(): void
    {
        if (!file_exists('/var/run/docker.sock')) {
            self::markTestSkipped('requires a live Docker socket');
        }

        $this->registry = new RegistryClient();
        try {
            $this->registry->topDigest(\App\Registry\ImageReference::parse('alpine:3'));
        } catch (\Throwable $e) {
            self::markTestSkipped('registry not reachable: ' . $e->getMessage());
        }

        $this->docker = new DockerClient();
        $this->repository = new StatusRepository(new Database(':memory:'));
        $this->config = new Config(
            checkIntervalSeconds: 86400,
            notifyChannels: [],
            backupEnabled: false,
            backupPath: null,
            backupVolumeName: 'x',
            backupRetentionDays: 14,
            backupDbHooks: [],
            containerPolicies: [],
            ollamaEnabled: false,
            ollamaHost: 'http://localhost:11434',
            ollamaModels: [],
            ollamaCheckIntervalSeconds: 604800,
            defaultPolicy: ContainerPolicy::Monitor,
        );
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

    public function testRefreshStoresWhatItFoundAndKnowsWhichUpdatesMayBeApplied(): void
    {
        $free = $this->createStaleContainer(hostConfig: ['RestartPolicy' => ['Name' => 'unless-stopped']]);
        $managed = $this->createStaleContainer(['com.docker.compose.project' => 'some-stack']);

        $result = $this->service(only: [$free, $managed])->refresh();

        self::assertCount(2, $result->statuses);
        self::assertSame(2, $result->updatesAvailable());

        $byName = [];
        foreach ($this->repository->loadContainers()['statuses'] as $status) {
            $byName[$status->name] = $status;
        }

        self::assertTrue($byName[$free]->updateAvailable);
        self::assertTrue($byName[$free]->canApply(), 'a free container with an update can be applied by hand');
        self::assertSame('unless-stopped', $byName[$free]->restartPolicy);
        self::assertSame('monitor', $byName[$free]->policy);

        // an update exists, but a Compose-managed container must not be recreated from here
        self::assertTrue($byName[$managed]->updateAvailable);
        self::assertFalse($byName[$managed]->canApply());
        self::assertStringContainsString('Compose', (string) $byName[$managed]->applyBlocker);
        self::assertSame('no', $byName[$managed]->restartPolicy);
    }

    public function testHelperContainersAndComposeOneOffsAreNotServices(): void
    {
        $this->docker->ensureImage('alpine:3');
        $make = function (array $labels): string {
            $payload = ['Image' => 'alpine:3', 'Cmd' => ['true']];
            if ($labels !== []) {
                $payload['Labels'] = $labels;
            }
            $id = $this->docker->createContainer($payload, 'helper-test-' . bin2hex(random_bytes(4)));
            $this->containerIdsToCleanup[] = $id;

            return ltrim($this->docker->inspectContainer($id)['Name'], '/');
        };
        $service = $make([]);
        $helper = $make(HelperContainers::labels());
        $oneOff = $make(['com.docker.compose.oneoff' => 'True', 'com.docker.compose.project' => 'x']);

        $this->service(only: [$service, $helper, $oneOff])->refresh();

        $names = array_map(static fn ($s) => $s->name, $this->repository->loadContainers()['statuses']);
        self::assertSame([$service], $names, 'only the real service is listed');
    }

    public function testStoppedContainersAreListedButNotChecked(): void
    {
        $this->docker->ensureImage('alpine:3');
        $id = $this->docker->createContainer(['Image' => 'alpine:3', 'Cmd' => ['true']], 'stopped-test-' . bin2hex(random_bytes(4)));
        $this->containerIdsToCleanup[] = $id;
        $name = ltrim($this->docker->inspectContainer($id)['Name'], '/');

        $this->service(only: [$name])->refresh();

        $status = $this->repository->loadContainers()['statuses'][0];
        self::assertSame($name, $status->name);
        self::assertFalse($status->isRunning());
        self::assertFalse($status->updateAvailable);
        self::assertNull($status->status, 'a stopped container is not checked against the registry');
    }

    public function testTheCallbackSeesEveryRunningContainerWithItsOutcome(): void
    {
        $name = $this->createStaleContainer();
        $seen = [];

        $this->service(only: [$name])->refresh(function (string $n, ?UpdateOutcome $outcome, ?\Throwable $error) use (&$seen): void {
            $seen[$n] = [$outcome?->check->updateAvailable, $error];
        });

        self::assertSame([$name => [true, null]], $seen);
    }

    /**
     * @param string[] $only
     */
    private function service(array $only): StatusService
    {
        $puller = new ImagePuller($this->docker, $this->registry, sys_get_temp_dir() . '/image-dl-test');
        $runner = new UpdateRunner(new UpdateChecker($this->docker, $this->registry), $this->config, $puller);

        return new StatusService(
            $this->docker,
            $runner,
            $this->config,
            $this->repository,
            null,
            static fn (string $name): bool => in_array($name, $only, true),
        );
    }
}
