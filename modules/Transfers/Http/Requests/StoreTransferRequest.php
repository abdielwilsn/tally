<?php

namespace Modules\Transfers\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Wallets\Models\Wallet;

class StoreTransferRequest extends FormRequest
{
    /**
     * Customer-facing endpoints sit behind a trusted authentication layer.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * UUIDs mean the same in any letter case, but the self-transfer and retry
     * checks compare them as text, so use the lower case that IDs are stored in.
     */
    protected function prepareForValidation(): void
    {
        foreach (['sourceWalletId', 'destinationWalletId'] as $walletIdField) {
            $walletId = $this->input($walletIdField);

            if (is_string($walletId)) {
                $this->merge([$walletIdField => Str::lower($walletId)]);
            }
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'sourceWalletId' => ['bail', 'required', 'string', 'uuid', Rule::exists(Wallet::class, 'id')],
            'destinationWalletId' => ['bail', 'required', 'string', 'uuid', 'different:sourceWalletId', Rule::exists(Wallet::class, 'id')],
            // Amount in kobo, as a JSON integer. Strings ("5000"), fractions (50.5, 5000.0)
            // and values beyond 64 bits are rejected.
            'amount' => ['bail', 'required', 'integer:strict', 'min:1'],
            // Idempotency key, unique per source wallet. Letters, digits, ".", "_", ":" and "-".
            'reference' => ['bail', 'required', 'string', 'max:100', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._:\-]*\z/'],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'amount.integer' => 'The amount must be a whole number of kobo.',
            'amount.min' => 'The amount must be at least 1 kobo.',
            'destinationWalletId.different' => 'A wallet cannot transfer to itself.',
            'reference.regex' => 'The reference may only contain letters, numbers, dots, underscores, colons and hyphens.',
        ];
    }
}
