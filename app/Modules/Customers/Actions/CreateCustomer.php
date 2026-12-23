<?php

namespace App\Modules\Customers\Actions;

use App\Modules\Customers\Exceptions\CustomerEmailAlreadyRegistered;
use App\Modules\Customers\Models\Customer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreateCustomer
{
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
        } catch (UniqueConstraintViolationException) {
            throw new CustomerEmailAlreadyRegistered;
        }
    }
}
