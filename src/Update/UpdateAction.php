<?php

declare(strict_types=1);

namespace App\Update;

enum UpdateAction: string
{
    /** No update was available; nothing to do. */
    case UpToDate = 'up_to_date';

    /** Image is pinned by digest - it can't move, so there is nothing to compare. */
    case Pinned = 'pinned';

    /** No registry reference / digest info to compare against. */
    case NotCheckable = 'not_checkable';

    /** Update available, policy=monitor: reported only, nothing downloaded or touched. */
    case Monitored = 'monitored';

    /** Update available, policy=pull-only: new image downloaded, running container untouched. */
    case Pulled = 'pulled';

    /** Update available, policy=restart: needs the apply step (dashboard button / scheduler setting), nothing touched yet. */
    case RecreatePending = 'recreate_pending';
}
