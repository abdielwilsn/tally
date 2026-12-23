<?php

namespace App\Modules\Wallets\Http\Requests;

use App\Modules\Customers\Models\Customer;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreWalletRequest extends FormRequest
{
    /**
     * Customer-facing endpoints sit behind a trusted authentication layer.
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
            'customerId' => ['bail', 'required', 'string', 'uuid', Rule::exists(Customer::class, 'id')],
        ];
    }

    /**
     * The customer the wallet will belong to.
     */
    public function customer(): Customer
    {
        return Customer::query()->findOrFail($this->string('customerId')->value());
    }
}
