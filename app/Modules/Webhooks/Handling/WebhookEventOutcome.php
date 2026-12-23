<?php

namespace App\Modules\Webhooks\Handling;

use App\Modules\Webhooks\Enums\WebhookEventStatus;
use App\Modules\Webhooks\Enums\WebhookOutcomeReason;

/**
 * What was decided about one webhook event, ready to be recorded on it.
 */
final readonly class WebhookEventOutcome
{
    private function __construct(
        public WebhookEventStatus $status,
        public ?WebhookOutcomeReason $reason = null,
        public ?string $depositTransactionId = null,
    ) {}

    public static function processed(string $depositTransactionId): self
    {
        return new self(WebhookEventStatus::Processed, depositTransactionId: $depositTransactionId);
    }

    /**
     * An earlier event already had this effect, so nothing was done again.
     */
    public static function duplicateOf(string $depositTransactionId): self
    {
        return new self(WebhookEventStatus::Duplicate, depositTransactionId: $depositTransactionId);
    }

    public static function rejected(WebhookOutcomeReason $reason): self
    {
        return new self(WebhookEventStatus::Rejected, $reason);
    }

    public static function ignored(WebhookOutcomeReason $reason): self
    {
        return new self(WebhookEventStatus::Ignored, $reason);
    }
}
