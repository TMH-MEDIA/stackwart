<?php

declare(strict_types=1);

namespace App\Plan;

use App\Plan\Activity\ActivityService;
use App\Status\ContainerStatus;
use App\Status\StatusRepository;
use App\Update\JobLauncher;
use App\Update\UpdateJobStore;

/**
 * Called by the scheduler on every tick: starts the ordered update run when
 * its time has come - and, if the user asked to wait until nothing is running,
 * only when that is true. It never forces an update through activity: if the
 * wait runs out, the run is dropped and the user is told.
 */
final class PlannedRunService
{
    /**
     * @param \Closure(string, string): mixed $notify title, message
     */
    public function __construct(
        private readonly PlannedRunRepository $runs,
        private readonly ActivityService $activity,
        private readonly JobLauncher $launcher,
        private readonly StatusRepository $statuses,
        private readonly UpdateJobStore $jobs,
        private readonly \Closure $notify,
    ) {
    }

    public function tick(?int $now = null): void
    {
        $now ??= time();
        $run = $this->runs->pending();

        if ($run === null || $now < $run->startAt || $this->jobs->isRunning()) {
            return;
        }

        if ($run->waitForIdle) {
            $busy = $this->busyContainers($run->names);
            if ($busy !== []) {
                if ($now >= $run->deadlineAt) {
                    $this->runs->setStatus($run->id, PlannedRun::EXPIRED);
                    ($this->notify)(
                        'Stackwart: Update nicht durchgeführt',
                        'Es war nie ein ruhiger Moment: ' . implode(', ', $busy) . ' waren bis zum Ende der Wartezeit aktiv. Es wurde nichts verändert - im Dashboard neu planen.',
                    );
                }

                return; // keep waiting
            }
        }

        try {
            $this->launcher->launch($run->names);
        } catch (\Throwable $e) {
            $this->runs->setStatus($run->id, PlannedRun::EXPIRED);
            ($this->notify)('Stackwart: Update nicht gestartet', $e->getMessage());

            return;
        }

        $this->runs->setStatus($run->id, PlannedRun::STARTED);
        ($this->notify)('Stackwart: Update-Lauf gestartet', count($run->names) . ' Container: ' . implode(', ', $run->names) . '. Das Ergebnis kommt nach dem Lauf.');
    }

    /**
     * @param string[] $names
     * @return string[]
     */
    private function busyContainers(array $names): array
    {
        $byName = [];
        foreach ($this->statuses->loadContainers()['statuses'] ?? [] as $s) {
            $byName[$s->name] = $s;
        }

        $busy = [];
        foreach ($names as $name) {
            $status = $byName[$name] ?? null;
            if ($status instanceof ContainerStatus && $this->activity->report($status)->busy) {
                $busy[] = $name;
            }
        }

        return $busy;
    }
}
