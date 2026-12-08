<?php

declare(strict_types=1);

namespace App\Update;

use App\Compose\ComposeApplier;
use App\Compose\ComposePlanService;
use App\Plan\TimingRepository;
use App\Status\StatusService;

/**
 * Works through an update run created by the dashboard, one container after
 * the other, writing its progress to the job file. Every container is checked
 * AGAIN right before it is touched: the dashboard's list may be hours old,
 * and an update that has meanwhile been applied (or made impossible, e.g. the
 * container was removed) must not be applied blindly.
 */
final class UpdateJobRunner
{
    public function __construct(
        private readonly UpdateChecker $checker,
        private readonly RestartExecutor $executor,
        private readonly UpdateJobStore $store,
        private readonly StatusService $status,
        /** remembers how long each update took, for the plan's time estimates */
        private readonly ?TimingRepository $timings = null,
        /** called once with the finished job, e.g. to send the result notification */
        private readonly ?\Closure $onFinished = null,
        /** compose-managed services: plans and applies version updates through the setup's own files */
        private readonly ?ComposePlanService $composePlans = null,
        private readonly ?ComposeApplier $composeApplier = null,
    ) {
    }

    public function run(string $jobId): void
    {
        $job = $this->store->latest();
        if ($job === null || $job['id'] !== $jobId) {
            throw new UpdateException("update run {$jobId} not found");
        }

        $job['pid'] = getmypid();
        // how long each takes (by earlier runs): the overall bar weighs a slow service more than a quick one
        foreach ($job['items'] as $i => $item) {
            $job['items'][$i]['weight'] = $this->timings?->estimate($item['name'])['seconds'] ?? UpdateSteps::DEFAULT_WEIGHT;
        }
        $this->store->save($job);

        try {
            foreach ($job['items'] as $i => $item) {
                $result = $this->process($item, $job, $i);
                // the weight stays (the finished container still counts in the overall bar); the station it stood at does not
                $job['items'][$i] = $result + ['weight' => $item['weight'], 'finishedAt' => time()];
                $this->store->save($job);
            }
        } finally {
            $this->executor->onProgress(null);
            try {
                $this->status->refresh(); // so the dashboard shows the new state as soon as it flips to "finished"
            } catch (\Throwable) {
            }
            $job['status'] = 'finished';
            $job['finishedAt'] = time();
            $this->store->save($job);

            if ($this->onFinished !== null) {
                try {
                    ($this->onFinished)($job);
                } catch (\Throwable) {
                    // a failing notification must not turn a finished run into a crashed one
                }
            }
        }
    }

    /**
     * A compose-managed service: the version goes into the setup's files and
     * every service that shares it is recreated - all or nothing.
     *
     * @return array<string, mixed>
     */
    private function processCompose(string $name, UpdateCheckResult $check): array
    {
        $plans = $this->composePlans->planGroup($name);
        foreach ($plans as $member => $plan) {
            if (!$plan->canApply()) {
                return ['name' => $name, 'state' => 'skipped', 'message' => "{$member}: " . implode(' ', $plan->blockers ?: ['nicht anwendbar'])];
            }
        }

        $startedAt = microtime(true);
        $result = $this->composeApplier->apply($plans);

        if (!$result->success) {
            $message = 'Update fehlgeschlagen, auf den Stand davor zurückgesetzt: ' . implode(' ', $result->problems);
            if ($result->manual !== []) {
                $message .= ' ACHTUNG, von Hand zu prüfen: ' . implode(' ', $result->manual);
            }

            return ['name' => $name, 'state' => 'rolled_back', 'message' => $message];
        }

        $this->timings?->record($name, (int) round(microtime(true) - $startedAt));
        $first = reset($plans);

        return [
            'name' => $name,
            'state' => 'updated',
            'message' => 'aktualisiert auf ' . $check->version->newer . ' (' . implode(', ', $result->updated) . '), Version in ' . basename($first->changes[0]->file) . ' eingetragen',
        ];
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed> $job
     * @return array<string, mixed>
     */
    private function process(array $item, array &$job, int $index): array
    {
        $name = $item['name'];
        $job['items'][$index]['state'] = 'running';
        $job['items'][$index]['startedAt'] = time();
        $this->store->save($job);

        // each station an update reaches goes into the job file, so the page can draw the bars
        $this->executor->onProgress(function (string $step) use (&$job, $index): void {
            $current = $job['items'][$index];
            $job['items'][$index]['base'] = UpdateSteps::baseAfterReaching($current, $step);
            $job['items'][$index]['step'] = $step;
            $job['items'][$index]['stepAt'] = time();
            $this->store->save($job);
        });

        try {
            $check = $this->checker->check($name);

            if ($check->composeProject !== null && $check->hasVersionUpdate() && !$check->isSelf && $this->composeApplier !== null && $this->composePlans !== null) {
                return $this->processCompose($name, $check);
            }

            $blocker = $check->manualApplyBlocker();
            if ($blocker !== null) {
                return ['name' => $name, 'state' => 'skipped', 'message' => $blocker];
            }

            $startedAt = microtime(true);
            $target = $check->targetImage();
            $result = $this->executor->recreateWithNewImage($name, $target);
        } catch (\Throwable $e) {
            return ['name' => $name, 'state' => 'failed', 'message' => $e->getMessage()];
        }

        if ($result->rolledBack) {
            return ['name' => $name, 'state' => 'rolled_back', 'message' => 'Update fehlgeschlagen, automatisch auf den alten Stand zurückgerollt: ' . $result->error];
        }

        $this->timings?->record($name, (int) round(microtime(true) - $startedAt));

        return ['name' => $name, 'state' => 'updated', 'message' => "aktualisiert ({$target}), Backup vor dem Update angelegt"];
    }
}
