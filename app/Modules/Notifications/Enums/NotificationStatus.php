<?php

namespace App\Modules\Notifications\Enums;

enum NotificationStatus: string
{
    /** Waiting for its first or next attempt, or claimed by a worker right now. */
    case Pending = 'pending';

    /** The provider accepted it. Terminal. */
    case Delivered = 'delivered';

    /** Every allowed attempt failed. Stays here until an operator retries it. */
    case Failed = 'failed';
}
