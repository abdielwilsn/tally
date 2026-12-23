<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Modules\Customers\Models\Customer;
use Modules\Notifications\Actions\AttemptNotificationDelivery;
use Modules\Notifications\Jobs\DeliverNotification;
use Modules\Notifications\Models\Notification;
use Modules\Wallets\Models\Wallet;
use Modules\Webhooks\Actions\ReceivePaymentXEvent;

beforeEach(function () {
    $this->logPath = tempnam(sys_get_temp_dir(), 'tally-log-');
    config(['logging.default' => 'single', 'logging.channels.single.path' => $this->logPath]);
    Log::forgetChannel('single');
});

afterEach(fn () => unlink($this->logPath));

/**
 * @return list<array{message: string, level_name: string, context: array<string, mixed>, extra: array<string, mixed>}>
 */
function writtenLogRecords(string $logPath): array
{
    return array_map(
        fn (string $logLine): array => json_decode($logLine, true, flags: JSON_THROW_ON_ERROR),
        file($logPath, FILE_IGNORE_NEW_LINES),
    );
}

function sendTransferOf(int $amount, string $correlationId): string
{
    $sourceWallet = Wallet::factory()->withBalance(10000)->create();
    $destinationWallet = Wallet::factory()->create();

    return test()->postJson('/transfers', [
        'sourceWalletId' => $sourceWallet->id,
        'destinationWalletId' => $destinationWallet->id,
        'amount' => $amount,
        'reference' => 'TRF-1',
    ], ['X-Correlation-ID' => $correlationId])->json('data.id') ?? '';
}

it('traces a transfer and its notifications through one correlation ID', function () {
    $transferId = sendTransferOf(5000, 'req-1');

    $records = collect(writtenLogRecords($this->logPath));
    expect($records->pluck('extra.correlation_id')->unique()->all())->toBe(['req-1'])
        ->and($records->pluck('context.transaction_id')->unique()->all())->toBe([$transferId])
        ->and($records->pluck('message')->countBy()->all())->toEqualCanonicalizing(['Delivered a notification.' => 2, 'Completed a transfer.' => 1])
        ->and($records->firstWhere('message', 'Completed a transfer.')['context']['reference'])->toBe('TRF-1');
});

it('logs a business refusal by its code, without treating it as an error', function () {
    sendTransferOf(20000, 'req-refused');

    $records = writtenLogRecords($this->logPath);
    expect($records)->toHaveCount(1)
        ->and($records[0])->toMatchArray([
            'message' => 'Refused a request.',
            'level_name' => 'INFO',
            'context' => ['code' => 'insufficient_funds'],
            'extra' => ['correlation_id' => 'req-refused'],
        ]);
});

it('logs an unexpected failure with its cause but without the customer\'s details', function () {
    DB::statement('ALTER TABLE customers RENAME COLUMN name TO full_name');

    $this->postJson('/customers', ['name' => 'Ada Obi', 'email' => 'ada@example.test'], ['X-Correlation-ID' => 'req-broken'])->assertInternalServerError();

    $records = writtenLogRecords($this->logPath);
    expect($records)->toHaveCount(1)
        ->and($records[0]['level_name'])->toBe('ERROR')
        ->and($records[0]['extra']['correlation_id'])->toBe('req-broken')
        ->and($records[0]['message'])->toContain('column "name" of relation "customers" does not exist')
        ->and($records[0]['context']['exception']['trace'])->not->toBeEmpty();
    expect(file_get_contents($this->logPath))
        ->not->toContain('Ada Obi')
        ->not->toContain('ada@example.test');
});

it('leaves out the row values PostgreSQL adds to an error', function (string $unexpectedRule, string $loggedCause) {
    // The name imitates the text Laravel adds after the values, to try to end the removal early.
    $name = 'Ada (Connection: Obi';
    Customer::factory()->create(['name' => $name]);
    DB::statement($unexpectedRule);

    $this->postJson('/customers', ['name' => $name, 'email' => 'ada@example.test'])->assertInternalServerError();

    $record = writtenLogRecords($this->logPath)[0];
    expect($record['message'])->toContain($loggedCause)
        ->and($record['context']['exception']['message'])->toBe($record['message'])
        ->and($record['context']['exception']['previous']['message'])->toContain($loggedCause)
        ->and($record['context']['exception']['trace'])->not->toBeEmpty();
    expect(file_get_contents($this->logPath))
        ->not->toContain('Obi')
        ->not->toContain('ada@example.test');
})->with([
    'the whole row' => ['ALTER TABLE customers ADD CONSTRAINT customers_name_length_check CHECK (length(name) < 5) NOT VALID', 'violates check constraint "customers_name_length_check"'],
    'the clashing key' => ['CREATE UNIQUE INDEX customers_name_unique ON customers (name)', 'violates unique constraint "customers_name_unique"'],
]);

it('names the background job that failed and the request that queued it', function () {
    config(['queue.default' => 'database']);
    $this->app->bind(AttemptNotificationDelivery::class, fn () => throw new RuntimeException('Simulated bug in the job.'));
    Context::add('correlation_id', 'req-queued-it');
    dispatch(new DeliverNotification('0193f7a4-0000-7000-8000-000000000000'));
    Context::flush();

    Artisan::call('queue:work', ['--once' => true]);

    $records = collect(writtenLogRecords($this->logPath));
    $failedJobRecord = $records->firstWhere('message', 'A background job failed.');
    expect($failedJobRecord['context'])->toMatchArray([
        'job' => DeliverNotification::class,
        'job_id' => DB::table('failed_jobs')->value('uuid'),
        'attempts' => 1,
        'exception_class' => RuntimeException::class,
    ]);
    expect($records->pluck('message')->all())->toContain('Simulated bug in the job.')
        ->and($records->pluck('extra.correlation_id')->unique()->all())->toBe(['req-queued-it']);
});

it('logs a retry queued by the sweeper under the original request', function () {
    Artisan::call('notifications:provider', ['mode' => 'down']);
    sendTransferOf(5000, 'req-original');
    Artisan::call('notifications:provider', ['mode' => 'up']);
    Notification::query()->update(['next_attempt_at' => now()->subMinute()]);
    file_put_contents($this->logPath, '');
    Context::flush();

    Artisan::call('notifications:dispatch-due');

    $records = collect(writtenLogRecords($this->logPath));
    expect($records->where('message', 'Delivered a notification.'))->toHaveCount(2)
        ->and($records->pluck('extra.correlation_id')->unique()->all())->toBe(['req-original']);
});

it('logs the PaymentX reference whatever happens to the event', function (mixed $reference, string $status, ?string $loggedReference) {
    app(ReceivePaymentXEvent::class)->handle([
        'eventId' => 'evt-1',
        'eventType' => 'deposit.success',
        'data' => ['reference' => $reference, 'walletId' => Wallet::factory()->create()->id, 'amount' => 25000, 'currency' => 'NGN', 'status' => $status],
    ]);

    $handledEventRecord = collect(writtenLogRecords($this->logPath))->firstWhere('message', 'Handled a PaymentX event.');
    expect($handledEventRecord['context']['reference'])->toBe($loggedReference);
})->with([
    'credited' => ['DEP-2026-001', 'successful', 'DEP-2026-001'],
    'rejected' => ['DEP-2026-001', 'failed', 'DEP-2026-001'],
    'far too long' => [str_repeat('x', 5000), 'successful', str_repeat('x', 100).'...'],
    'not text' => [['DEP-2026-001'], 'successful', null],
]);

it('logs why a scheduled command failed, although Laravel discards what it prints', function () {
    // Started the way compose.yaml starts the scheduler: "3>&2" lets the command it runs reach this stderr.
    $scheduler = Process::env([
        'LOG_CHANNEL' => 'stderr',
        'LOG_STDERR_STREAM' => 'php://fd/3',
        'DB_DATABASE' => 'no_such_database',
    ])->run(escapeshellarg(PHP_BINARY).' artisan schedule:run 3>&2');

    expect($scheduler->errorOutput())->toContain('database \\"no_such_database\\" does not exist');
});
