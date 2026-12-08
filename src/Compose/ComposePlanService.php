<?php

declare(strict_types=1);

namespace App\Compose;

use App\Docker\DockerClient;
use App\Registry\ImageReference;
use App\Registry\RegistryClient;
use App\Status\ContainerStatus;
use App\Update\UpdateChecker;
use App\Version\VersionUpdate;

/**
 * Plans compose updates from live data: reads the container's labels, the
 * files behind them, and - for a whole group of services that share a
 * version variable - finds every container that moves along.
 */
final class ComposePlanService
{
    /** @var array<int, array{source: string, destination: string}>|null the tool's own bind mounts (read once) */
    private ?array $ownBinds = null;

    public function __construct(
        private readonly DockerClient $docker,
        private readonly UpdateChecker $checker,
        private readonly RegistryClient $registry,
        private readonly ?StackBridge $bridge = null,
    ) {
    }

    /**
     * Plans for every compose-managed container that has a newer version.
     *
     * @param ContainerStatus[] $statuses
     * @return array<string, ComposePlan> container name => plan
     */
    public function forStatuses(array $statuses): array
    {
        $plans = [];
        foreach ($statuses as $status) {
            if ($status->composeProject === null || !$status->isRunning() || $status->version?->newer === null) {
                continue;
            }
            try {
                $plans[$status->name] = $this->planFor($status->name, $status->version);
            } catch (\Throwable $e) {
                $plans[$status->name] = new ComposePlan((string) $status->composeProject, $status->name, $status->version->current, (string) $status->version->newer, [], [$e->getMessage()]);
            }
        }

        return $plans;
    }

    public function planFor(string $containerName, ?VersionUpdate $version = null): ComposePlan
    {
        $labels = $this->docker->inspectContainer($containerName)['Config']['Labels'] ?? [];
        $version ??= $this->checker->check($containerName)->version;

        if ($version === null || $version->newer === null) {
            return new ComposePlan((string) ($labels['com.docker.compose.project'] ?? ''), (string) ($labels['com.docker.compose.service'] ?? $containerName), '', '', [], ['Es gibt keine neue Version, die angeboten werden kann.']);
        }

        return $this->plannerFor($labels)->plan($labels, $version, fn (string $reference): string => $this->registry->topDigest(ImageReference::parse($reference)));
    }

    /**
     * The plan for a container AND for every running container of the services
     * that read the same version variable - they are updated together or not at all.
     * The container asked about comes first.
     *
     * @return array<string, ComposePlan> container name => plan
     */
    public function planGroup(string $containerName): array
    {
        $primary = $this->planFor($containerName);
        $plans = [$containerName => $primary];
        if (!$primary->canApply()) {
            return $plans;
        }

        $version = $this->checker->check($containerName)->version;
        foreach ($primary->groupServices as $service) {
            $containers = $this->docker->listContainers(false, ['label' => [
                'com.docker.compose.project=' . $primary->project,
                'com.docker.compose.service=' . $service,
            ]]);
            foreach ($containers as $summary) {
                $name = ltrim((string) ($summary['Names'][0] ?? $summary['Id']), '/');
                if (isset($plans[$name])) {
                    continue;
                }
                // same variable, same value: the sibling moves from and to the same version
                $plans[$name] = $this->planFor($name, $version);
            }
        }

        return $plans;
    }

    /**
     * A planner that finds the setup's folder: where it is mounted into the tool, or - if it is not and
     * the user allowed it - in a copy made through a helper container (StackBridge).
     *
     * @param array<string, string> $labels
     */
    private function plannerFor(array $labels): ComposePlanner
    {
        if ($this->ownBinds === null) {
            try {
                $mounts = $this->docker->inspectContainer((string) gethostname())['Mounts'] ?? [];
            } catch (\Throwable) {
                $mounts = [];
            }
            $this->ownBinds = PathMapper::fromMounts($mounts)->binds();
        }
        $paths = new PathMapper($this->ownBinds);

        if ($this->bridge === null) {
            return new ComposePlanner($paths);
        }
        $configFile = trim(explode(',', $labels['com.docker.compose.project.config_files'] ?? '')[0]);
        if ($configFile === '' || $paths->toLocal($configFile) !== null) {
            return new ComposePlanner($paths);
        }
        if (!$this->bridge->isAllowed()) {
            return new ComposePlanner($paths, StackBridge::CONSENT_MARKER);
        }
        $bind = $this->bridge->open($configFile);

        return new ComposePlanner($bind === null ? $paths : $paths->withBinds([$bind]));
    }
}
