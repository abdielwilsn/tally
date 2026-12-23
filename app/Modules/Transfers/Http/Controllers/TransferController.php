<?php

namespace App\Modules\Transfers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Ledger\Exceptions\InsufficientFunds;
use App\Modules\Transfers\Actions\InitiateTransfer;
use App\Modules\Transfers\Exceptions\TransferReferenceConflict;
use App\Modules\Transfers\Http\Requests\StoreTransferRequest;
use App\Modules\Transfers\Http\Resources\TransferResource;
use App\Modules\Transfers\Models\Transfer;
use Illuminate\Http\JsonResponse;

class TransferController extends Controller
{
    /**
     * Initiate a transfer.
     *
     * Moves `amount` kobo from the source wallet to the destination wallet atomically.
     *
     * **Idempotent:** `reference` is unique per source wallet. Retrying with identical
     * details returns the original transfer with status `200` and the header
     * `Idempotent-Replayed: true`, without moving money again. Reusing a reference
     * with a different destination or amount returns `409`.
     *
     * A `422` is either a validation error (`errors` lists the fields) or
     * `{"code": "insufficient_funds"}` when the source wallet cannot cover the amount;
     * neither moves any money.
     *
     * @throws InsufficientFunds
     * @throws TransferReferenceConflict
     */
    public function store(StoreTransferRequest $request, InitiateTransfer $initiateTransfer): JsonResponse
    {
        $transferOutcome = $initiateTransfer->handle(
            $request->string('sourceWalletId')->value(),
            $request->string('destinationWalletId')->value(),
            $request->integer('amount'),
            $request->string('reference')->value(),
        );

        if ($transferOutcome->wasReplayed) {
            /** @status 200 The original transfer, returned for an identical retry. No money moved. */
            return (new TransferResource($transferOutcome->transfer))
                ->response()
                ->header('Idempotent-Replayed', 'true');
        }

        /** @status 201 The transfer was completed. */
        return (new TransferResource($transferOutcome->transfer))
            ->response()
            ->setStatusCode(201)
            ->header('Idempotent-Replayed', 'false');
    }

    /**
     * Retrieve a transfer.
     */
    public function show(Transfer $transfer): TransferResource
    {
        return new TransferResource($transfer->load('transaction'));
    }
}
