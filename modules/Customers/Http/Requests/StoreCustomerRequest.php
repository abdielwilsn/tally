<?php

namespace Modules\Customers\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreCustomerRequest extends FormRequest
{
    /**
     * Valid UTF-8 without control characters. PostgreSQL text cannot hold a NUL:
     * everything after it would be silently dropped when the customer is saved.
     */
    private const string NO_CONTROL_CHARACTERS = 'regex:/\A\P{Cc}+\z/u';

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
            'name' => ['bail', 'required', 'string', 'max:200', self::NO_CONTROL_CHARACTERS],
            'email' => ['bail', 'required', 'string', 'max:320', self::NO_CONTROL_CHARACTERS, 'email:rfc'],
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
            'name.regex' => 'The name may not contain control characters.',
            'email.regex' => 'The email may not contain control characters.',
        ];
    }
}
