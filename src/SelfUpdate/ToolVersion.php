<?php

declare(strict_types=1);

namespace App\SelfUpdate;

/**
 * The version of this copy of Stackwart. A release is the Git tag "v" + this number; the self-update
 * refuses a package whose number does not match its tag. Keep the line below exactly in this form.
 */
final class ToolVersion
{
    public const CURRENT = '0.1.2';

    public static function isNewer(?string $version): bool
    {
        return $version !== null && preg_match('/^\d+\.\d+\.\d+$/', $version) === 1
            && version_compare($version, self::CURRENT, '>');
    }
}
