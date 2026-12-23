<?php

namespace Tests\Support\Concurrency;

use App\Modules\Ledger\Exceptions\InsufficientFunds;
use App\Modules\Transfers\Actions\InitiateTransfer;
use App\Modules\Transfers\Exceptions\TransferReferenceConflict;
use Throwable;

/**
 * Runs one transfer inside a separate PHP process (via the Concurrency
 * process driver), with its own database connection.
 *
 * Every process sleeps until the same start instant, so the transfers hit
 * PostgreSQL at the same moment instead of one after another as each
 * process finishes booting.
 */
final readonly class AttemptTransfer
{
    public function __construct(
        private string $sourceWalletId,
        private string $destinationWalletId,
        private int $amount,
        private string $reference,
        private float $startAt,
    ) {}

    /**
     * @return array{outcome: string, transferId: string|null, error: string|null}
     */
    public function __invoke(): array
    {
        $initiateTransfer = app(InitiateTransfer::class);

        usleep(max(0, (int) (($this->startAt - microtime(true)) * 1_000_000)));

        try {
            $transferOutcome = $initiateTransfer->handle($this->sourceWalletId, $this->destinationWalletId, $this->amount, $this->reference);

            return ['outcome' => $transferOutcome->wasReplayed ? 'replayed' : 'created', 'transferId' => $transferOutcome->transfer->transaction_id, 'error' => null];
        } catch (InsufficientFunds) {
            return ['outcome' => 'insufficient_funds', 'transferId' => null, 'error' => null];
        } catch (TransferReferenceConflict) {
            return ['outcome' => 'conflict', 'transferId' => null, 'error' => null];
        } catch (Throwable $exception) {
            return ['outcome' => 'error', 'transferId' => null, 'error' => $exception::class.': '.$exception->getMessage()];
        }
    }
}
