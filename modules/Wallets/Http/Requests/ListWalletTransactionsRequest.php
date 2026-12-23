<?php

namespace Modules\Wallets\Http\Requests;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\Ledger\Enums\EntryDirection;
use Modules\Ledger\Enums\TransactionType;
use Modules\Wallets\Queries\TransactionHistoryCursor;
use Modules\Wallets\Queries\TransactionHistoryFilters;

class ListWalletTransactionsRequest extends FormRequest
{
    public const int DEFAULT_LIMIT = 20;

    public const int MAX_LIMIT = 100;

    /** Earlier dates cannot match anything, and PostgreSQL has no year zero. */
    private const int EARLIEST_YEAR = 1970;

    /**
     * A calendar date, or an ISO 8601 date-time with an offset ("Z" or
     * "+01:00") and optional milliseconds (as JavaScript's toISOString()
     * sends) or microseconds.
     */
    private const string DATE_FORMATS = 'date_format:Y-m-d,Y-m-d\TH:i:sp,Y-m-d\TH:i:sP,Y-m-d\TH:i:s.vp,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.up,Y-m-d\TH:i:s.uP';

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
            // Entry side: "debit" is money out of the wallet, "credit" is money in.
            'type' => ['sometimes', 'string', Rule::enum(EntryDirection::class)],
            'transactionType' => ['sometimes', 'string', Rule::enum(TransactionType::class)],
            // Inclusive. A date alone means the start of that day (from) or its end (to), in UTC.
            'from' => ['sometimes', 'string', self::DATE_FORMATS],
            'to' => ['sometimes', 'string', self::DATE_FORMATS],
            // Inclusive bounds in kobo.
            'minAmount' => ['sometimes', 'integer', 'min:1'],
            'maxAmount' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
            // The nextCursor value from the previous page.
            'cursor' => ['sometimes', 'string', 'max:200'],
        ];
    }

    /**
     * Checks that need more than one field, or a decoded value.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $from = $this->parseDateBoundary('from', endOfDay: false);
                $to = $this->parseDateBoundary('to', endOfDay: true);

                foreach (['from' => $from, 'to' => $to] as $fieldName => $dateBoundary) {
                    if ($dateBoundary !== null && $dateBoundary->year < self::EARLIEST_YEAR) {
                        $validator->errors()->add($fieldName, "The {$fieldName} date must be in ".self::EARLIEST_YEAR.' or later.');
                    }
                }

                if ($from !== null && $to !== null && $to->lessThan($from)) {
                    $validator->errors()->add('to', 'The to date must not be before the from date.');
                }

                if ($this->filled(['minAmount', 'maxAmount']) && $this->integer('maxAmount') < $this->integer('minAmount')) {
                    $validator->errors()->add('maxAmount', 'The max amount must not be less than the min amount.');
                }

                if ($this->filled('cursor') && TransactionHistoryCursor::decode($this->string('cursor')->value()) === null) {
                    $validator->errors()->add('cursor', 'The cursor is invalid.');
                }
            },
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
            'from.date_format' => 'The from date must be a date (2026-12-23) or an ISO 8601 date-time with an offset.',
            'to.date_format' => 'The to date must be a date (2026-12-23) or an ISO 8601 date-time with an offset.',
            'minAmount.integer' => 'The min amount must be a whole number of kobo.',
            'maxAmount.integer' => 'The max amount must be a whole number of kobo.',
        ];
    }

    public function filters(): TransactionHistoryFilters
    {
        return new TransactionHistoryFilters(
            direction: $this->enum('type', EntryDirection::class),
            transactionType: $this->enum('transactionType', TransactionType::class),
            from: $this->parseDateBoundary('from', endOfDay: false),
            to: $this->parseDateBoundary('to', endOfDay: true),
            minAmount: $this->filled('minAmount') ? $this->integer('minAmount') : null,
            maxAmount: $this->filled('maxAmount') ? $this->integer('maxAmount') : null,
            limit: $this->filled('limit') ? $this->integer('limit') : self::DEFAULT_LIMIT,
            beforeEntryId: $this->filled('cursor') ? TransactionHistoryCursor::decode($this->string('cursor')->value()) : null,
        );
    }

    private function parseDateBoundary(string $fieldName, bool $endOfDay): ?CarbonImmutable
    {
        if (! $this->filled($fieldName)) {
            return null;
        }

        $dateInput = $this->string($fieldName)->value();

        if (strlen($dateInput) === 10) {
            $startOfDay = CarbonImmutable::createFromFormat('!Y-m-d', $dateInput, 'UTC');

            return $endOfDay ? $startOfDay->endOfDay() : $startOfDay;
        }

        return CarbonImmutable::parse($dateInput);
    }
}
