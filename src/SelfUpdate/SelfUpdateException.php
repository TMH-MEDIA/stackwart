<?php

declare(strict_types=1);

namespace App\SelfUpdate;

/** Why Stackwart cannot update itself right now, in words for the dashboard. */
final class SelfUpdateException extends \RuntimeException
{
}
