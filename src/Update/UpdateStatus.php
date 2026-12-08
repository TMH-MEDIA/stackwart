<?php

declare(strict_types=1);

namespace App\Update;

enum UpdateStatus: string
{
    case UpToDate = 'up_to_date';
    case UpdateAvailable = 'update_available';

    /** Image reference carries a digest (repo@sha256:...): by definition never moves, an update means changing the pin. */
    case Pinned = 'pinned';

    /** No registry reference or no local digest info to compare against (e.g. a locally built image). */
    case NotCheckable = 'not_checkable';
}
