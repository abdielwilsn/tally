<?php

namespace Modules\Customers\Http\Controllers;

use App\Http\Controllers\Controller;
use Modules\Customers\Actions\CreateCustomer;
use Modules\Customers\Exceptions\CustomerEmailAlreadyRegistered;
use Modules\Customers\Http\Requests\StoreCustomerRequest;
use Modules\Customers\Http\Resources\CustomerResource;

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
        return new CustomerResource($createCustomer->handle(
            $request->string('name')->value(),
            $request->string('email')->value(),
        ));
    }
}
