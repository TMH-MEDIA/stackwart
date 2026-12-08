<?php

declare(strict_types=1);

namespace App\Bootstrap;

use App\Backup\BackupService;
use App\Check\CheckContext;
use App\Check\LiveProbes;
use App\Check\SystemCheck;
use App\Compose\ComposeApplier;
use App\Compose\ComposePlanService;
use App\Compose\DockerStackFolder;
use App\Compose\StackBridge;
use App\Config\Config;
use App\Config\Paths;
use App\Config\Secrets;
use App\Docker\DockerClient;
use App\Docker\DockerDesktopChecker;
use App\Docker\ImagePuller;
use App\Notify\NotificationService;
use App\Ollama\OllamaClient;
use App\Ollama\OllamaInventory;
use App\Ollama\OllamaModelStatus;
use App\Ollama\OllamaRegistry;
use App\Task\ProcessTaskLauncher;
use App\Task\TaskLauncher;
use App\Task\TaskStore;
use App\Plan\Activity\ActivityProvider;
use App\Plan\Activity\ActivityService;
use App\Plan\Activity\N8nActivityProvider;
use App\Plan\PlanBuilder;
use App\Plan\PlannedRunRepository;
use App\Plan\PlannedRunService;
use App\Plan\TimingRepository;
use App\Version\VersionFinder;
use App\Update\JobLauncher;
use App\Update\ProcessJobLauncher;
use App\Ollama\OllamaModelChecker;
use App\Registry\RegistryClient;
use App\Restore\ContainerConfigTranslator;
use App\Restore\RestoreService;
use App\Schedule\Scheduler;
use App\SelfUpdate\ReleaseSource;
use App\SelfUpdate\SelfUpdater;
use App\Storage\Database;
use App\Status\StatusRepository;
use App\Status\StatusService;
use App\Storage\SettingsRepository;
use App\Update\RestartExecutor;
use App\Update\UpdateChecker;
use App\Update\UpdateJobStore;
use App\Update\UpdateRunner;

/**
 * Wires the whole object graph from a loaded Config, so the CLI scripts, the
 * scheduler and the dashboard don't each repeat (and drift apart on) the same
 * dozen constructor calls.
 */
final class Services
{
    public readonly DockerClient $docker;
    public readonly Config $config;
    public readonly Database $db;
    public readonly SettingsRepository $settings;
    public readonly RegistryClient $registry;
    public readonly ImagePuller $puller;
    public readonly UpdateChecker $updateChecker;
    public readonly UpdateRunner $updateRunner;
    public readonly BackupService $backup;
    public readonly RestoreService $restore;
    public readonly RestartExecutor $restartExecutor;
    public readonly OllamaModelChecker $ollamaChecker;
    public readonly Scheduler $scheduler;
    public readonly StatusRepository $statusRepository;
    public readonly DockerDesktopChecker $dockerDesktop;
    public readonly StatusService $statusService;
    public readonly UpdateJobStore $jobStore;
    public readonly TimingRepository $timings;
    public readonly PlanBuilder $planBuilder;
    public readonly PlannedRunRepository $plannedRuns;
    public readonly ActivityService $activity;
    public readonly JobLauncher $jobLauncher;
    public readonly PlannedRunService $plannedRunService;
    public readonly string $configPath;
    public readonly Secrets $secrets;
    public readonly ComposePlanService $composePlans;
    public readonly ComposeApplier $composeApplier;
    public readonly TaskStore $taskStore;
    public readonly TaskLauncher $taskLauncher;
    public readonly OllamaInventory $ollamaInventory;
    public readonly OllamaRegistry $ollamaRegistry;
    public readonly OllamaModelStatus $ollamaStatus;
    public readonly string $dataDir;
    public readonly SelfUpdater $selfUpdater;

    public function __construct(
        public readonly Config $yamlConfig,
        string $dbPath = '/data/updates.db',
        string $imageWorkDir = '/data/image-dl',
        ?\Closure $log = null,
        ?string $configPath = null,
        ?JobLauncher $jobLauncher = null,
        ?TaskLauncher $taskLauncher = null,
        ?OllamaRegistry $ollamaRegistry = null,
    ) {
        $this->configPath = $configPath ?? Paths::configFile();
        $this->docker = new DockerClient();
        $this->db = new Database($dbPath);
        $this->settings = new SettingsRepository($this->db, $yamlConfig);
        // everything below runs on config.yaml + whatever was changed in the dashboard
        $this->config = $this->settings->effectiveConfig();
        $config = $this->config;
        $this->registry = new RegistryClient(60, $log);
        $this->puller = new ImagePuller($this->docker, $this->registry, $imageWorkDir, log: $log);
        $this->updateChecker = new UpdateChecker($this->docker, $this->registry, new VersionFinder(
            $this->registry,
            rules: fn () => $this->settings->versionRules(),
            platform: function (): string {
                $version = $this->docker->version();

                return ($version['Os'] ?? 'linux') . '/' . ($version['Arch'] ?? 'amd64');
            },
        ));
        $this->updateRunner = new UpdateRunner($this->updateChecker, $config, $this->puller);

        $translator = new ContainerConfigTranslator();
        $this->backup = new BackupService($this->docker, $this->db, (string) $config->backupPath, $config->backupVolumeName, $config->backupRetentionDays);
        $this->restore = new RestoreService($this->docker, $this->db, $translator, (string) $config->backupPath, $config->backupVolumeName);
        $this->restartExecutor = new RestartExecutor($this->docker, $this->backup, $this->restore, $translator, $this->puller);
        $this->ollamaChecker = new OllamaModelChecker(new OllamaClient($config->ollamaHost), $config->ollamaPullMissing);

        $this->statusRepository = new StatusRepository($this->db);
        $this->dockerDesktop = new DockerDesktopChecker($this->docker);
        // the setup's folder is reached through a helper container (only once the user allowed it in the dashboard)
        $stackBridge = new StackBridge(new DockerStackFolder($this->docker), allowed: fn (): bool => $this->settings->stackAccess());
        $this->composePlans = new ComposePlanService($this->docker, $this->updateChecker, $this->registry, $stackBridge);
        $this->composeApplier = new ComposeApplier($this->restartExecutor, $this->restore, $this->puller, dirname($dbPath) . '/compose-backups', $log, $stackBridge);
        $releases = new ReleaseSource();
        $this->selfUpdater = new SelfUpdater($this->docker, $this->puller, $releases, dirname($dbPath));
        $this->statusService = new StatusService($this->docker, $this->updateRunner, $config, $this->statusRepository, $this->dockerDesktop, composePlans: $this->composePlans, checkToolRelease: function () use ($releases): void {
            $latest = $releases->latest();
            if ($latest !== null) {
                $this->settings->setLatestToolRelease($latest);
            }
        });
        $this->jobStore = new UpdateJobStore(dirname($dbPath) . '/jobs');

        $this->timings = new TimingRepository($this->db);
        $this->planBuilder = new PlanBuilder($this->timings);
        $this->plannedRuns = new PlannedRunRepository($this->db);
        $this->jobLauncher = $jobLauncher ?? new ProcessJobLauncher($this->jobStore, $this->configPath, dirname(__DIR__, 2));
        // long things (update check, Ollama model check) run as background tasks, never inside the web request
        $this->dataDir = dirname($dbPath);
        $this->taskStore = new TaskStore(dirname($dbPath) . '/tasks');
        $this->taskLauncher = $taskLauncher ?? new ProcessTaskLauncher($this->taskStore, $this->configPath, dirname(__DIR__, 2));
        $this->ollamaInventory = new OllamaInventory($config->ollamaHost, dirname($dbPath) . '/ollama-tags.json');
        // OLLAMA_REGISTRY_URL: a mirror, or a stand-in for tests; the public registry otherwise
        $this->ollamaRegistry = $ollamaRegistry ?? new OllamaRegistry(getenv('OLLAMA_REGISTRY_URL') ?: OllamaRegistry::DEFAULT_URL);
        $this->ollamaStatus = new OllamaModelStatus($this->ollamaRegistry, $this->statusRepository);

        $settings = $this->settings;
        $this->secrets = new Secrets(Paths::secretsFile());
        // tokens named in the settings (e.g. the ntfy token of a notification channel) are read by variable name
        $this->secrets->exportToEnvironment();
        $secrets = $this->secrets;
        $this->activity = new ActivityService(
            $this->docker,
            $settings->activityN8n()['container'],
            static function () use ($settings, $secrets): ?ActivityProvider {
                $n8n = $settings->activityN8n();
                $key = $secrets->get($n8n['key_env']);

                return $n8n['url'] !== '' && $key !== '' ? N8nActivityProvider::overHttp($n8n['url'], $key) : null;
            },
        );
        $this->plannedRunService = new PlannedRunService(
            $this->plannedRuns,
            $this->activity,
            $this->jobLauncher,
            $this->statusRepository,
            $this->jobStore,
            static fn (string $title, string $message) => (new NotificationService($settings->notifyChannels()))->send($title, $message),
        );

        $this->scheduler = new Scheduler(
            $this->statusService,
            $this->restartExecutor,
            $this->ollamaChecker,
            $config,
            $this->settings,
            $this->db,
            $this->plannedRunService,
            $this->ollamaStatus,
            $this->ollamaInventory,
            fn (): bool => $this->selfUpdater->isRunning(),
        );
    }

    /**
     * The system check for this installation (what is configured decides which service tests apply).
     */
    public function systemCheck(): SystemCheck
    {
        $n8n = $this->settings->activityN8n();
        $n8nKey = $this->secrets->get($n8n['key_env']);

        $ntfy = [];
        foreach ($this->settings->notifyChannels() as $channel) {
            $url = (string) ($channel['url'] ?? '');
            // a copied example topic is never contacted (see NotificationService)
            if (($channel['type'] ?? '') === 'ntfy' && $url !== '' && !str_contains($url, 'DEINE-TOPIC-HIER')) {
                $ntfy[] = $url;
            }
        }

        return new SystemCheck(
            new LiveProbes($this->docker, $this->db, $n8nKey !== '' ? $n8nKey : null),
            new CheckContext(
                dataDir: $this->dataDir,
                backupDir: (string) ($this->config->backupPath ?? '/backups'),
                configFile: $this->configPath,
                secretsFile: Paths::secretsFile(),
                ollamaHost: $this->config->ollamaEnabled ? $this->config->ollamaHost : null,
                n8nUrl: $n8n['url'] !== '' ? $n8n['url'] : null,
                n8nKeySet: $n8nKey !== '',
                ntfyUrls: $ntfy,
            ),
            proxySet: LiveProbes::proxySet(),
        );
    }
}
