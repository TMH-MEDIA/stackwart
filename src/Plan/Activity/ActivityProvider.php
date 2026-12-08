<?php

declare(strict_types=1);

namespace App\Plan\Activity;

interface ActivityProvider
{
    public function describe(): ActivityReport;
}
