<?php

namespace App\Modules\Webhooks\Enums;

enum WebhookEventStatus: string
{
    /** Recorded, not yet decided. Stays here if processing crashes; a redelivery retries it. */
    case Received = 'received';

    /** The deposit was credited by this event. */
    case Processed = 'processed';

    /** The deposit had already been credited (by another event ID); nothing moved. */
    case Duplicate = 'duplicate';

    /** Refused for a business reason; nothing moved. */
    case Rejected = 'rejected';

    /** Authentic but not an event type that moves money. */
    case Ignored = 'ignored';
}
