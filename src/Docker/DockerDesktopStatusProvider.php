<?php

declare(strict_types=1);

namespace App\Docker;

interface DockerDesktopStatusProvider
{
    public function check(): DockerDesktopStatus;
}
