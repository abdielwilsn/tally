<?php

namespace Modules\Customers\Actions;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Customers\Exceptions\CustomerEmailAlreadyRegistered;
use Modules\Customers\Models\Customer;

class CreateCustomer
{
    private const string UNIQUE_EMAIL_INDEX = 'customers_email_lower_unique';

    /**
     * Register a customer.
     *
     * Email uniqueness is enforced by a case-insensitive unique index rather
     * than a validation query, so two simultaneous sign-ups with the same
     * email cannot both succeed. The insert runs in its own (nested)
     * transaction so a violation rolls back cleanly inside a caller's
     * transaction on PostgreSQL.
     *
     * @throws CustomerEmailAlreadyRegistered
     */
    public function handle(string $name, string $email): Customer
    {
        try {
            return DB::transaction(fn (): Customer => Customer::query()->create([
                'name' => trim($name),
                'email' => Str::lower(trim($email)),
            ]));
        } catch (UniqueConstraintViolationException $uniqueConstraintViolation) {
            // Only the email index means the email is taken. Any other clash is a real bug, so let it surface.
            if ($uniqueConstraintViolation->index !== self::UNIQUE_EMAIL_INDEX) {
                throw $uniqueConstraintViolation;
            }

            throw new CustomerEmailAlreadyRegistered;
        }
    }
}
