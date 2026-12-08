<?php

declare(strict_types=1);

namespace App\Status;

use App\Compose\ComposePlanService;
use App\Config\Config;
use App\Docker\DockerClient;
use App\Docker\HelperContainers;
use App\Docker\DockerDesktopStatusProvider;
use App\Update\UpdateOutcome;
use App\Update\UpdateRunner;

/**
 * Runs a full update check over every container (and Docker Desktop) and
 * stores the result. The one place that does this, so the dashboard's
 * "Jetzt pruefen" button and the scheduler see exactly the same thing.
 */
final class StatusService
{
    public function __construct(
        private readonly DockerClient $docker,
        private readonly UpdateRunner $updateRunner,
        private readonly Config $config,
        private readonly StatusRepository $repository,
        private readonly ?DockerDesktopStatusProvider $dockerDesktop = null,
        /**
         * Optional allow-list predicate (container name => bool). Production
         * leaves it null; tests pass one so they never touch the real stack
         * they run alongside.
         */
        private readonly ?\Closure $containerFilter = null,
        /** plans how newer versions would get into compose-managed services, stored with every check */
        private readonly ?ComposePlanService $composePlans = null,
        /** looks whether a newer Stackwart has been released; part of every check */
        private readonly ?\Closure $checkToolRelease = null,
    ) {
    }

    /**
     * @param (\Closure(string, ?UpdateOutcome, ?\Throwable): void)|null $onContainer called for every running container
     *        with its outcome (or the error) - lets the scheduler send notifications / auto-apply in the same pass
     */
    public function refresh(?\Closure $onContainer = null): RefreshResult
    {
        $statuses = [];

        foreach ($this->docker->listContainers(all: true) as $summary) {
            $name = ltrim($summary['Names'][0] ?? $summary['Id'], '/');
            if (HelperContainers::isNotAService((array) ($summary['Labels'] ?? []))) {
                continue; // backup/restore helpers and `compose run` one-offs are not services
            }
            if ($this->containerFilter !== null && !($this->containerFilter)($name)) {
                continue;
            }

            $compose = $summary['Labels']['com.docker.compose.project'] ?? null;
            $policy = $this->config->policyFor($name)->value;
            $restartPolicy = $this->restartPolicyOf($name);

            if (($summary['State'] ?? '') !== 'running') {
                $statuses[] = ContainerStatus::notRunning($name, (string) $summary['State'], (string) $summary['Image'], $compose, $policy, $restartPolicy);
                continue;
            }

            try {
                $outcome = $this->updateRunner->run($name);
            } catch (\Throwable $e) {
                $statuses[] = ContainerStatus::failed($name, (string) $summary['Image'], $compose, $policy, $restartPolicy, $e->getMessage());
                if ($onContainer !== null) {
                    $onContainer($name, null, $e);
                }
                continue;
            }

            $statuses[] = ContainerStatus::fromOutcome($outcome, $restartPolicy);
            if ($onContainer !== null) {
                $onContainer($name, $outcome, null);
            }
        }

        $this->repository->saveContainers($statuses);

        if ($this->composePlans !== null) {
            try {
                $this->repository->saveComposePlans($this->composePlans->forStatuses($statuses));
            } catch (\Throwable) {
                // planning is an extra: a failure here must not lose the check result
            }
        }

        $desktop = null;
        if ($this->dockerDesktop !== null) {
            try {
                $desktop = $this->dockerDesktop->check();
                $this->repository->saveDockerDesktop($desktop);
            } catch (\Throwable) {
                // a failing feed must not throw away the container results
            }
        }

        if ($this->checkToolRelease !== null) {
            try {
                ($this->checkToolRelease)();
            } catch (\Throwable) {
                // GitHub not answering must not throw away the results either
            }
        }

        return new RefreshResult($statuses, $desktop);
    }

    private function restartPolicyOf(string $name): string
    {
        try {
            $policy = (string) ($this->docker->inspectContainer($name)['HostConfig']['RestartPolicy']['Name'] ?? '');
        } catch (\Throwable) {
            return 'no';
        }

        return $policy === '' ? 'no' : $policy;
    }
}
