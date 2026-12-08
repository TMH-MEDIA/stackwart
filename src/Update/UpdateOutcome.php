<?php

declare(strict_types=1);

namespace App\Update;

use App\Config\ContainerPolicy;

final class UpdateOutcome
{
    public function __construct(
        public readonly UpdateCheckResult $check,
        public readonly ContainerPolicy $policy,
        public readonly UpdateAction $action,
    ) {
    }
}
