<?php

namespace Modules\Transfers\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Modules\Ledger\Exceptions\InsufficientFunds;
use Modules\Transfers\Actions\InitiateTransfer;
use Modules\Transfers\Exceptions\TransferReferenceConflict;
use Modules\Transfers\Http\Requests\StoreTransferRequest;
use Modules\Transfers\Http\Resources\TransferResource;
use Modules\Transfers\Models\Transfer;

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
            // An identical retry: the original transfer is returned and no money moves.
            return (new TransferResource($transferOutcome->transfer))
                ->response()
                ->header('Idempotent-Replayed', 'true');
        }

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
