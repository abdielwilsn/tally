<?php

namespace App\Modules\Transfers\Actions;

use App\Modules\Transfers\Models\Transfer;

/**
 * The result of initiating a transfer: either a newly created transfer, or
 * the original one returned for an identical retry (no money moved again).
 */
final readonly class TransferOutcome
{
    public function __construct(
        public Transfer $transfer,
        public bool $wasReplayed,
    ) {}
}
