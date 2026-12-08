<?php

declare(strict_types=1);

namespace App\Plan;

use App\Docker\DockerDesktopStatus;
use App\Status\ContainerStatus;
use App\Update\UpdateCheckResult;

final class PlanBuilder
{
    public function __construct(private readonly TimingRepository $timings)
    {
    }

    /**
     * @param ContainerStatus[] $statuses
     */
    public function build(array $statuses, ?DockerDesktopStatus $desktop, array $composePlans = []): UpdatePlan
    {
        $items = [];
        $manual = [];
        $majorNotes = [];
        $waiting = [];

        // compose services that share a version variable are ONE entry: the first of them leads, the others move along
        $leaderOf = [];
        $members = [];
        $keyLeader = [];
        foreach ($statuses as $s) {
            $plan = $composePlans[$s->name] ?? null;
            if ($plan === null || !$plan->canApply()) {
                continue;
            }
            $leader = null;
            foreach ($plan->changes as $change) {
                $leader ??= $keyLeader[$change->key()] ?? null;
            }
            $leader ??= $s->name;
            foreach ($plan->changes as $change) {
                $keyLeader[$change->key()] = $leader;
            }
            $leaderOf[$s->name] = $leader;
            if ($leader !== $s->name) {
                $members[$leader][] = $s->name;
            }
        }

        foreach ($statuses as $s) {
            if ($s->version?->newerMajor !== null) {
                $majorNotes[] = [
                    'name' => $s->name,
                    'current' => $s->version->current,
                    'newerMajor' => $s->version->newerMajor,
                    'repository' => $s->version->repository,
                    'published' => $s->version->majorPublished,
                    'eligibleAt' => $s->version->majorEligibleAt,
                ];
            }
            if ($s->version?->waitingTag !== null) {
                $waiting[] = ['name' => $s->name, 'current' => $s->version->current, 'tag' => $s->version->waitingTag, 'until' => $s->version->waitingUntil];
            }

            if (!$s->updateAvailable) {
                continue;
            }

            // a compose-managed service the tool can update through the setup's own files
            $composePlan = $composePlans[$s->name] ?? null;
            if ($composePlan !== null && $s->version?->newer !== null) {
                if (!$composePlan->canApply()) {
                    $manual[] = [
                        'name' => $s->name,
                        'image' => $s->image,
                        'reason' => implode(' ', $composePlan->blockers),
                        'change' => $s->versionChange(),
                        'kind' => $composePlan->fileVersion !== null ? ManualExplanation::SETUP_DIFFERS : ManualExplanation::COMPOSE_BLOCKED,
                        'running' => $s->version->current,
                        'fileVersion' => $composePlan->fileVersion,
                        'blockers' => $composePlan->blockers,
                    ];
                    continue;
                }
                if (($leaderOf[$s->name] ?? $s->name) !== $s->name) {
                    continue; // listed with its group's leader
                }

                $estimate = $this->timings->estimate($s->name);
                $files = array_values(array_unique(array_map(static fn ($c) => basename($c->file), $composePlan->changes)));
                $items[] = new PlanItem(
                    $s->name,
                    $s->image,
                    // what earlier runs measured under the leader is the time of the WHOLE group; only the guess is per service
                    $estimate['measured'] ? $estimate['seconds'] : $estimate['seconds'] * (1 + count($members[$s->name] ?? [])),
                    $estimate['measured'],
                    [],
                    $s->restartPolicy,
                    $s->versionChange(),
                    $s->version?->kind,
                    $members[$s->name] ?? [],
                    implode(', ', $files),
                );
                continue;
            }

            if (!$s->canApply()) {
                $manual[] = [
                    'name' => $s->name,
                    'image' => $s->image,
                    'reason' => (string) ($s->applyBlocker ?? $s->error ?? 'nicht automatisch möglich'),
                    'change' => $s->versionChange(),
                    'kind' => match (true) {
                        UpdateCheckResult::isSelfBlocker($s->applyBlocker) => ManualExplanation::SELF,
                        $s->composeProject !== null => ManualExplanation::COMPOSE_FLOATING,
                        default => ManualExplanation::OTHER,
                    },
                ];
                continue;
            }

            $estimate = $this->timings->estimate($s->name);
            $items[] = new PlanItem(
                $s->name,
                $s->image,
                $estimate['seconds'],
                $estimate['measured'],
                $this->othersWithImage($statuses, $s),
                $s->restartPolicy,
                $s->versionChange(),
                $s->version?->kind,
            );
        }

        return new UpdatePlan($items, $manual, $desktop, $majorNotes, $waiting);
    }

    /**
     * @param ContainerStatus[] $statuses
     * @return string[]
     */
    private function othersWithImage(array $statuses, ContainerStatus $self): array
    {
        $names = [];
        foreach ($statuses as $other) {
            if ($other->name !== $self->name && $other->isRunning() && $other->image === $self->image) {
                $names[] = $other->name;
            }
        }

        return $names;
    }
}
