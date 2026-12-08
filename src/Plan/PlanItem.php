<?php

declare(strict_types=1);

namespace App\Plan;

/**
 * One container that can be updated in the plan, with what the user needs
 * to know to decide: how long it is away and who shares its image.
 */
final class PlanItem
{
    /**
     * @param string[] $sharesImageWith other containers using the same image - they are NOT updated along
     */
    public function __construct(
        public readonly string $name,
        public readonly string $image,
        public readonly int $estimatedSeconds,
        /** true if the estimate comes from earlier runs of this container, false for the default guess */
        public readonly bool $estimateMeasured,
        public readonly array $sharesImageWith = [],
        public readonly string $restartPolicy = 'no',
        /** "2.37.11 -> 2.44.6" for a version update; null when the same tag was rebuilt */
        public readonly ?string $change = null,
        /** "patch" / "minor" for version updates */
        public readonly ?string $kind = null,
        /** other containers that move to the new version together with this one (shared version variable) */
        public readonly array $groupMembers = [],
        /** compose-managed: the file(s) the new version is written into */
        public readonly ?string $writesTo = null,
    ) {
    }
}
