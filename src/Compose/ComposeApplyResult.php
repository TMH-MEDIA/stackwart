<?php

declare(strict_types=1);

namespace App\Compose;

final class ComposeApplyResult
{
    /**
     * @param string[] $updated containers now running the new version
     * @param string[] $problems what went wrong (empty on success)
     * @param string[] $manual things the tool could not undo and the user must look at
     */
    public function __construct(
        public readonly bool $success,
        public readonly array $updated,
        public readonly array $problems,
        public readonly array $manual = [],
        /** where the copies of the edited files are kept */
        public readonly ?string $fileBackupDir = null,
    ) {
    }
}
