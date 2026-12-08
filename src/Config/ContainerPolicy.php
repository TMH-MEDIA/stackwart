<?php

declare(strict_types=1);

namespace App\Config;

enum ContainerPolicy: string
{
    case Restart = 'restart';
    case PullOnly = 'pull-only';
    case Monitor = 'monitor';
}
