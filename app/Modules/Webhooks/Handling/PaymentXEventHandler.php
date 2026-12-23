<?php

namespace App\Modules\Webhooks\Handling;

/**
 * What another module implements to act on one type of PaymentX event.
 *
 * The Webhooks module checks, records and locks every event, then hands it
 * to the handler for its type, without depending on the module that handles
 * it. A module adds its handler by tagging it with this interface's name in
 * its service provider.
 */
interface PaymentXEventHandler
{
    /**
     * The PaymentX event type this handler acts on, e.g. "deposit.success".
     */
    public function handledEventType(): string;

    /**
     * Act on the event and report what was decided.
     *
     * Runs inside the database transaction that holds the event's row lock
     * and records the returned outcome, so the handler's changes and the
     * outcome are saved together or not at all. An exception rolls both back
     * and leaves the event "received", to be tried again. A handler must
     * therefore not call the network or commit anything on its own.
     *
     * @param  string  $eventId  PaymentX's ID for the event
     * @param  array<array-key, mixed>  $eventData  the event's "data", authentic but not yet validated
     */
    public function handle(string $eventId, array $eventData): WebhookEventOutcome;
}
