<?php

namespace App\Modules\Deposits\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates only the envelope needed to record the event. The deposit
 * details inside `data` are checked while processing, so a signed event
 * with bad details is still recorded with the reason it was rejected.
 */
class PaymentXWebhookRequest extends FormRequest
{
    /**
     * Authenticity is established by the signature middleware.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // PaymentX's unique ID for this event.
            'eventId' => ['required', 'string', 'max:100', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._:\-]*\z/'],
            // Only "deposit.success" credits a wallet; other types are acknowledged and ignored.
            'eventType' => ['required', 'string', 'max:100'],
            'data' => ['required', 'array'],
            // The provider's reference for the underlying deposit; credited at most once.
            'data.reference' => ['sometimes'],
            // UUID of the wallet to credit.
            'data.walletId' => ['sometimes'],
            // Amount in kobo, as a JSON integer.
            'data.amount' => ['sometimes'],
            // Must be "NGN".
            'data.currency' => ['sometimes'],
            // Must be "successful".
            'data.status' => ['sometimes'],
        ];
    }

    /**
     * The complete event exactly as PaymentX sent it.
     *
     * @return array{eventId: string, eventType: string, data: array<string, mixed>}
     */
    public function eventPayload(): array
    {
        /** @var array{eventId: string, eventType: string, data: array<string, mixed>} */
        return $this->json()->all();
    }
}
