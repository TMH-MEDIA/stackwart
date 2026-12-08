<?php

declare(strict_types=1);

namespace App\Version;

/**
 * How long a new version must have been out before the tool offers it. A
 * waiting period gives the early adopters time to find the bugs - the
 * release that fixes them often follows within days. Major versions wait
 * longest, because they may change data formats and settings, and a data
 * migration cannot simply be undone by starting the old image again.
 */
final class VersionRules
{
    public const DEFAULT_PATCH_DAYS = 0;
    public const DEFAULT_MINOR_DAYS = 0;
    public const DEFAULT_MAJOR_DAYS = 28;

    public function __construct(
        public readonly int $patchDays = self::DEFAULT_PATCH_DAYS,
        public readonly int $minorDays = self::DEFAULT_MINOR_DAYS,
        public readonly int $majorDays = self::DEFAULT_MAJOR_DAYS,
    ) {
    }

    /**
     * @param string|null $kind "patch", "minor" or "major"
     */
    public function waitDays(?string $kind): int
    {
        return match ($kind) {
            VersionUpdate::PATCH => $this->patchDays,
            VersionUpdate::MINOR => $this->minorDays,
            'major' => $this->majorDays,
            default => 0,
        };
    }
}
