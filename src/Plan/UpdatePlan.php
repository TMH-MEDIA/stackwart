<?php

declare(strict_types=1);

namespace App\Plan;

use App\Docker\DockerDesktopStatus;

/**
 * Everything the "Update-Plan" screen shows: what can be updated here (with
 * checkboxes), what needs manual work, and Docker Desktop.
 */
final class UpdatePlan
{
    /**
     * @param PlanItem[] $items
     * @param array<int, array{name: string, image: string, reason: string}> $manual updates that exist but cannot be applied by this tool
     */
    public function __construct(
        public readonly array $items,
        public readonly array $manual,
        public readonly ?DockerDesktopStatus $desktop,
        /**
         * Newer MAJOR versions: reported, never applied by this tool (they can break things).
         *
         * @var array<int, array{name: string, current: string, newerMajor: string, repository: string, published: ?int, eligibleAt: ?int}>
         */
        public readonly array $majorNotes = [],
        /**
         * Newer versions that exist but have not waited long enough yet.
         *
         * @var array<int, array{name: string, current: string, tag: string, until: ?int}>
         */
        public readonly array $waiting = [],
    ) {
    }

    public function desktopUpdateAvailable(): bool
    {
        return $this->desktop !== null && $this->desktop->isDesktop && $this->desktop->updateAvailable;
    }

    public function isEmpty(): bool
    {
        return $this->items === [] && $this->manual === [] && !$this->desktopUpdateAvailable();
    }

    /**
     * How many services the entries cover: services that share a version are one entry but several services -
     * the number the status bar and the service list speak of.
     */
    public function serviceCount(): int
    {
        return array_sum(array_map(static fn (PlanItem $i) => 1 + count($i->groupMembers), $this->items));
    }

    /**
     * @return string[]
     */
    public function itemNames(): array
    {
        return array_map(static fn (PlanItem $i) => $i->name, $this->items);
    }
}
