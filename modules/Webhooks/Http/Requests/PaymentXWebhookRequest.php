<?php

namespace Modules\Webhooks\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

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
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $this->isPayloadStorable()) {
                    $validator->errors()->add('data', 'The event contains a value that cannot be stored.');
                }
            },
        ];
    }

    /**
     * Validate the signed JSON body itself, because that is what gets recorded.
     *
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        return $this->json()->all();
    }

    /**
     * PostgreSQL cannot store a NUL character in JSON, and JSON cannot express the
     * infinity that PHP reads from a number like 1e999. Without this check such an
     * event would fail with a 500 every time PaymentX sent it again.
     */
    private function isPayloadStorable(): bool
    {
        $payloadJson = json_encode($this->validationData());

        // json_encode writes a NUL as \u0000. An escaped backslash before "u0000" is ordinary text.
        return $payloadJson !== false
            && preg_match('/(?<!\\\\)(?:\\\\\\\\)*\\\\u0000/', $payloadJson) === 0;
    }

    /**
     * The complete event PaymentX sent, including fields we don't use. Laravel has
     * already trimmed whitespace around its text values.
     *
     * @return array{eventId: string, eventType: string, data: array<string, mixed>}
     */
    public function eventPayload(): array
    {
        /** @var array{eventId: string, eventType: string, data: array<string, mixed>} */
        return $this->json()->all();
    }
}
