<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Ledger\Actions\RecordOpeningBalance;
use Modules\Ledger\Enums\EntryDirection;
use Modules\Ledger\LedgerPoster;
use Modules\Ledger\Models\LedgerAccount;
use Modules\Ledger\Models\Transaction;
use Modules\Transfers\Models\Transfer;
use Modules\Wallets\Models\Wallet;

/**
 * @return array{sourceWalletId: string, destinationWalletId: string, amount: int, reference: string}
 */
function transferPayload(Wallet $source, Wallet $destination, int $amount = 5000, string $reference = 'TRF-2026-00001'): array
{
    return [
        'sourceWalletId' => $source->id,
        'destinationWalletId' => $destination->id,
        'amount' => $amount,
        'reference' => $reference,
    ];
}

function walletBalance(Wallet $wallet): int
{
    return (int) DB::table('ledger_accounts')->where('wallet_id', $wallet->id)->value('balance');
}

describe('store', function () {
    it('moves the amount between wallets and returns 201', function () {
        $source = Wallet::factory()->withBalance(10000)->create();
        $destination = Wallet::factory()->create();

        $response = $this->postJson('/transfers', transferPayload($source, $destination));

        $response->assertCreated()
            ->assertHeader('Idempotent-Replayed', 'false')
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.sourceWalletId', $source->id)
            ->assertJsonPath('data.destinationWalletId', $destination->id)
            ->assertJsonPath('data.amount', 5000)
            ->assertJsonPath('data.currency', 'NGN')
            ->assertJsonPath('data.reference', 'TRF-2026-00001');
        expect(walletBalance($source))->toBe(5000)
            ->and(walletBalance($destination))->toBe(5000);
    });

    it('records one transfer transaction with balanced debit and credit entries', function () {
        $source = Wallet::factory()->withBalance(10000)->create();
        $destination = Wallet::factory()->create();

        $transferId = $this->postJson('/transfers', transferPayload($source, $destination))->json('data.id');

        $transaction = Transaction::query()->with('entries')->findOrFail($transferId);
        expect($transaction->type->value)->toBe('transfer')
            ->and($transaction->amount)->toBe(5000);
        expect($transaction->entries->sortBy('id')->map->only('ledger_account_id', 'direction', 'amount', 'balance_after')->values()->toArray())->toBe([
            ['ledger_account_id' => $source->ledgerAccount->id, 'direction' => EntryDirection::Debit, 'amount' => 5000, 'balance_after' => 5000],
            ['ledger_account_id' => $destination->ledgerAccount->id, 'direction' => EntryDirection::Credit, 'amount' => 5000, 'balance_after' => 5000],
        ]);
        $this->assertDatabaseHas('transfers', ['transaction_id' => $transferId, 'reference' => 'TRF-2026-00001']);
    });

    it('allows a transfer of the entire balance', function () {
        $source = Wallet::factory()->withBalance(5000)->create();
        $destination = Wallet::factory()->create();

        $this->postJson('/transfers', transferPayload($source, $destination, 5000))->assertCreated();

        expect(walletBalance($source))->toBe(0);
    });

    it('returns the original transfer with 200 for an identical retry without moving money again', function () {
        $source = Wallet::factory()->withBalance(10000)->create();
        $destination = Wallet::factory()->create();
        $original = $this->postJson('/transfers', transferPayload($source, $destination))->assertCreated();

        $retry = $this->postJson('/transfers', transferPayload($source, $destination));

        $retry->assertOk()
            ->assertHeader('Idempotent-Replayed', 'true')
            ->assertExactJson($original->json());
        expect(walletBalance($source))->toBe(5000)
            ->and(walletBalance($destination))->toBe(5000)
            ->and(Transfer::query()->count())->toBe(1);
    });

    it('returns the original transfer when a retry writes a wallet ID in a different letter case', function (string $field) {
        $source = Wallet::factory()->withBalance(10000)->create();
        $destination = Wallet::factory()->create();
        $transferDetails = transferPayload($source, $destination);
        $original = $this->postJson('/transfers', $transferDetails)->assertCreated();

        $retry = $this->postJson('/transfers', [...$transferDetails, $field => Str::upper($transferDetails[$field])]);

        $retry->assertOk()->assertExactJson($original->json());
        expect(walletBalance($source))->toBe(5000)
            ->and(walletBalance($destination))->toBe(5000);
    })->with(['sourceWalletId', 'destinationWalletId']);

    it('returns the original transfer even when the wallet can no longer afford it', function () {
        $source = Wallet::factory()->withBalance(5000)->create();
        $destination = Wallet::factory()->create();
        $this->postJson('/transfers', transferPayload($source, $destination, 5000))->assertCreated();

        $retry = $this->postJson('/transfers', transferPayload($source, $destination, 5000));

        $retry->assertOk();
        expect(walletBalance($source))->toBe(0);
    });

    it('returns 409 when a reference is reused with different details', function (string $change) {
        $source = Wallet::factory()->withBalance(10000)->create();
        $destination = Wallet::factory()->create();
        $otherDestination = Wallet::factory()->create();
        $this->postJson('/transfers', transferPayload($source, $destination))->assertCreated();

        $conflicting = match ($change) {
            'amount' => transferPayload($source, $destination, 2000),
            'destination' => transferPayload($source, $otherDestination),
        };
        $response = $this->postJson('/transfers', $conflicting);

        $response->assertConflict()->assertExactJson([
            'message' => 'This reference was already used for a different transfer from the source wallet.',
            'code' => 'transfer_reference_conflict',
        ]);
        expect(walletBalance($source))->toBe(5000)
            ->and(walletBalance($otherDestination))->toBe(0)
            ->and(Transfer::query()->count())->toBe(1);
    })->with(['amount', 'destination']);

    it('returns 422 for insufficient funds and records nothing', function () {
        $source = Wallet::factory()->withBalance(4999)->create();
        $destination = Wallet::factory()->create();
        $transactionsBefore = Transaction::query()->count();

        $response = $this->postJson('/transfers', transferPayload($source, $destination, 5000));

        $response->assertUnprocessable()->assertExactJson([
            'message' => 'The source wallet does not have enough funds for this transaction.',
            'code' => 'insufficient_funds',
        ]);
        expect(walletBalance($source))->toBe(4999)
            ->and(walletBalance($destination))->toBe(0)
            ->and(Transaction::query()->count())->toBe($transactionsBefore)
            ->and(Transfer::query()->count())->toBe(0);
    });

    it('lets the same reference be retried after an insufficient funds refusal', function () {
        $source = Wallet::factory()->withBalance(4000)->create();
        $destination = Wallet::factory()->create();
        $this->postJson('/transfers', transferPayload($source, $destination))->assertUnprocessable();
        app(RecordOpeningBalance::class)->handle($source->ledgerAccount->id, 1000);

        $response = $this->postJson('/transfers', transferPayload($source, $destination));

        $response->assertCreated();
        expect(walletBalance($source))->toBe(0);
    });

    it('returns 422 for an unsupported amount', function (mixed $amount, string $message) {
        $source = Wallet::factory()->withBalance(10000)->create();
        $destination = Wallet::factory()->create();

        $response = $this->postJson('/transfers', [...transferPayload($source, $destination), 'amount' => $amount]);

        $response->assertUnprocessable()->assertJsonValidationErrors(['amount' => $message]);
        expect(walletBalance($source))->toBe(10000);
    })->with([
        'zero' => [0, 'The amount must be at least 1 kobo.'],
        'negative' => [-5000, 'The amount must be at least 1 kobo.'],
        'fractional' => [50.5, 'The amount must be a whole number of kobo.'],
        'numeric string' => ['5000', 'The amount must be a whole number of kobo.'],
        'boolean' => [true, 'The amount must be a whole number of kobo.'],
        'missing' => [null, 'The amount field is required.'],
    ]);

    it('returns 422 for amounts that are only representable as raw JSON', function (string $amountJson) {
        $source = Wallet::factory()->withBalance(10000)->create();
        $destination = Wallet::factory()->create();
        // json_encode() would turn these into plain integers, so send the JSON text as-is.
        $body = sprintf('{"sourceWalletId":"%s","destinationWalletId":"%s","amount":%s,"reference":"TRF-RAW"}', $source->id, $destination->id, $amountJson);

        $response = $this->call('POST', '/transfers', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: $body);

        $response->assertUnprocessable()->assertJsonValidationErrors(['amount' => 'The amount must be a whole number of kobo.']);
        expect(walletBalance($source))->toBe(10000);
    })->with([
        'float with no fraction' => '5000.0',
        'exponent notation' => '5e3',
        'beyond 64 bits' => '99999999999999999999',
    ]);

    it('treats a reference with surrounding whitespace as the same reference', function () {
        $source = Wallet::factory()->withBalance(10000)->create();
        $destination = Wallet::factory()->create();
        $this->postJson('/transfers', transferPayload($source, $destination, reference: 'TRF-2026-00001'))->assertCreated();

        // Laravel's TrimStrings middleware strips surrounding whitespace before validation.
        $retry = $this->postJson('/transfers', transferPayload($source, $destination, reference: " TRF-2026-00001\n"));

        $retry->assertOk()->assertJsonPath('data.reference', 'TRF-2026-00001');
        expect(walletBalance($source))->toBe(5000);
    });

    it('returns 422 for a transfer to the same wallet', function () {
        $wallet = Wallet::factory()->withBalance(10000)->create();

        $response = $this->postJson('/transfers', transferPayload($wallet, $wallet));

        $response->assertUnprocessable()->assertJsonValidationErrors(['destinationWalletId' => 'A wallet cannot transfer to itself.']);
        expect(walletBalance($wallet))->toBe(10000);
    });

    it('returns 422 for a transfer to the same wallet written in a different letter case', function () {
        $wallet = Wallet::factory()->withBalance(10000)->create();

        $response = $this->postJson('/transfers', [...transferPayload($wallet, $wallet), 'destinationWalletId' => Str::upper($wallet->id)]);

        $response->assertUnprocessable()->assertJsonValidationErrors(['destinationWalletId' => 'A wallet cannot transfer to itself.']);
        expect(walletBalance($wallet))->toBe(10000);
    });

    it('returns 422 when a wallet is malformed or does not exist', function (string $field, string $value, string $message) {
        $source = Wallet::factory()->withBalance(10000)->create();
        $destination = Wallet::factory()->create();

        $response = $this->postJson('/transfers', [...transferPayload($source, $destination), $field => $value]);

        $response->assertUnprocessable()->assertJsonValidationErrors([$field => $message]);
        expect(walletBalance($source))->toBe(10000);
    })->with([
        'unknown source' => ['sourceWalletId', '019b4b8e-0000-7000-8000-000000000000', 'The selected source wallet id is invalid.'],
        'unknown destination' => ['destinationWalletId', '019b4b8e-0000-7000-8000-000000000000', 'The selected destination wallet id is invalid.'],
        'malformed source' => ['sourceWalletId', 'wallet-001', 'The source wallet id field must be a valid UUID.'],
    ]);

    it('returns 422 for a missing or overlong reference, or one outside the allowed characters', function (?string $reference, string $message) {
        $source = Wallet::factory()->withBalance(10000)->create();
        $destination = Wallet::factory()->create();

        $response = $this->postJson('/transfers', [...transferPayload($source, $destination), 'reference' => $reference]);

        $response->assertUnprocessable()->assertJsonValidationErrors(['reference' => $message]);
    })->with([
        'missing' => [null, 'The reference field is required.'],
        'too long' => [str_repeat('A', 101), 'The reference field must not be greater than 100 characters.'],
        // The character rule keeps idempotency keys unambiguous and log-safe. SQL injection
        // is prevented separately, by parameter binding, for every value.
        'quotes, spaces and semicolons' => ["TRF-1'; DROP TABLE transfers;--", 'The reference may only contain letters, numbers, dots, underscores, colons and hyphens.'],
        'line break inside' => ["TRF-1\nTRF-2", 'The reference may only contain letters, numbers, dots, underscores, colons and hyphens.'],
        'look-alike dash' => ['TRF–1', 'The reference may only contain letters, numbers, dots, underscores, colons and hyphens.'],
    ]);

    it('leaves no partial records when the credit fails after the debit', function () {
        $source = Wallet::factory()->withBalance(10000)->create();
        $destination = Wallet::factory()->create();
        $transactionsBefore = Transaction::query()->count();
        $entriesBefore = DB::table('ledger_entries')->count();
        $this->app->instance(LedgerPoster::class, new class extends LedgerPoster
        {
            protected function recordEntryAndUpdateBalance(Transaction $transaction, LedgerAccount $account, EntryDirection $direction, int $amount): void
            {
                if ($direction === EntryDirection::Credit) {
                    throw new RuntimeException('Simulated crash between the debit and the credit.');
                }

                parent::recordEntryAndUpdateBalance($transaction, $account, $direction, $amount);
            }
        });

        $response = $this->postJson('/transfers', transferPayload($source, $destination));

        $response->assertInternalServerError();
        expect(walletBalance($source))->toBe(10000)
            ->and(walletBalance($destination))->toBe(0)
            ->and(Transaction::query()->count())->toBe($transactionsBefore)
            ->and(DB::table('ledger_entries')->count())->toBe($entriesBefore)
            ->and(Transfer::query()->count())->toBe(0);
    });

    it('neither creates nor destroys money across many transfers', function () {
        $wallets = Wallet::factory()->count(3)->withBalance(10000)->create();
        $totalBefore = DB::table('ledger_accounts')->where('kind', 'customer_wallet')->sum('balance');

        foreach ([[0, 1, 2500], [1, 2, 7000], [2, 0, 300], [0, 2, 9000], [1, 0, 12000]] as $index => [$from, $to, $amount]) {
            $this->postJson('/transfers', transferPayload($wallets[$from], $wallets[$to], $amount, "TRF-{$index}"));
        }

        expect(DB::table('ledger_accounts')->where('kind', 'customer_wallet')->sum('balance'))->toEqual($totalBefore)
            ->and(DB::table('ledger_accounts')->sum('balance'))->toEqual(0)
            ->and(DB::table('ledger_accounts')->where('kind', 'customer_wallet')->where('balance', '<', 0)->count())->toBe(0);
    });
});

describe('show', function () {
    it('returns a transfer', function () {
        $source = Wallet::factory()->withBalance(10000)->create();
        $destination = Wallet::factory()->create();
        $created = $this->postJson('/transfers', transferPayload($source, $destination));

        $response = $this->getJson('/transfers/'.$created->json('data.id'));

        $response->assertOk()->assertExactJson($created->json());
    });

    it('returns 404 for an unknown transfer', function () {
        $this->getJson('/transfers/019b4b8e-0000-7000-8000-000000000000')->assertNotFound()->assertJsonPath('code', 'not_found');
    });
});
