<?php

namespace App\Modules\Customers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Customers\Actions\CreateCustomer;
use App\Modules\Customers\Exceptions\CustomerEmailAlreadyRegistered;
use App\Modules\Customers\Http\Requests\StoreCustomerRequest;
use App\Modules\Customers\Http\Resources\CustomerResource;

class CustomerController extends Controller
{
    /**
     * Create a customer.
     *
     * The email address is stored in lower case and must be unique regardless of letter case.
     *
     * @throws CustomerEmailAlreadyRegistered
     */
    public function store(StoreCustomerRequest $request, CreateCustomer $createCustomer): CustomerResource
    {
        /** @status 201 */
        return new CustomerResource($createCustomer->handle(
            $request->string('name')->value(),
            $request->string('email')->value(),
        ));
    }
}
