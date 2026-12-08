<?php

declare(strict_types=1);

namespace App\Update;

use App\Config\Config;
use App\Config\ContainerPolicy;
use App\Docker\ImagePuller;

final class UpdateRunner
{
    public function __construct(
        private readonly UpdateChecker $checker,
        private readonly Config $config,
        private readonly ImagePuller $puller,
    ) {
    }

    /**
     * Checks one container and applies whatever its policy allows on its own:
     * `monitor` only reports (nothing is downloaded), `pull-only` downloads
     * the new image but leaves the container alone. A `restart`-policy
     * container with an update is reported as RecreatePending - actually
     * replacing it is the separate apply step (RestartExecutor).
     */
    public function run(string $containerName): UpdateOutcome
    {
        $policy = $this->config->policyFor($containerName);
        $check = $this->checker->check($containerName);

        $action = match ($check->status) {
            UpdateStatus::Pinned => UpdateAction::Pinned,
            UpdateStatus::NotCheckable => UpdateAction::NotCheckable,
            UpdateStatus::UpToDate => UpdateAction::UpToDate,
            UpdateStatus::UpdateAvailable => match ($policy) {
                ContainerPolicy::Monitor => UpdateAction::Monitored,
                ContainerPolicy::PullOnly => $this->pull($check),
                ContainerPolicy::Restart => UpdateAction::RecreatePending,
            },
        };

        return new UpdateOutcome($check, $policy, $action);
    }

    private function pull(UpdateCheckResult $check): UpdateAction
    {
        try {
            $this->puller->pull($check->image);
        } catch (\Throwable $e) {
            throw new UpdateException("Pull von {$check->image} fehlgeschlagen: {$e->getMessage()}", previous: $e);
        }

        return UpdateAction::Pulled;
    }
}
