<?php

namespace App\Modules\Customers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Customers\Actions\CreateCustomer;
use App\Modules\Customers\Http\Requests\StoreCustomerRequest;
use App\Modules\Customers\Http\Resources\CustomerResource;

class CustomerController extends Controller
{
    /**
     * Create a customer.
     */
    public function store(StoreCustomerRequest $request, CreateCustomer $createCustomer): CustomerResource
    {
        return new CustomerResource($createCustomer->handle(
            $request->string('name')->value(),
            $request->string('email')->value(),
        ));
    }
}
