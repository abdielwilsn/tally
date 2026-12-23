<?php

namespace App\Modules\Deposits\Console;

use App\Modules\Deposits\PaymentX\PaymentXSignature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Local stand-in for PaymentX: builds (or reads) a webhook body, signs it
 * with the configured secret and prints a ready-to-run curl command, or
 * sends it straight to the local webhook endpoint with --send.
 */
class SignPaymentXWebhook extends Command
{
    protected $signature = 'paymentx:sign
        {file? : Sign this JSON file exactly as-is instead of building a payload}
        {--wallet= : Wallet ID to credit (required when no file is given)}
        {--amount=25000 : Amount in kobo}
        {--reference= : Deposit reference (random when omitted)}
        {--event-id= : Event ID (random when omitted)}
        {--event-type=deposit.success : Event type}
        {--currency=NGN : Currency}
        {--status=successful : Deposit status}
        {--send : POST the signed request to the local webhook endpoint}';

    protected $description = 'Sign a PaymentX webhook body with the shared secret, for local testing';

    public function handle(): int
    {
        $webhookSecret = config('services.paymentx.webhook_secret');

        if (! is_string($webhookSecret) || $webhookSecret === '') {
            $this->error('PAYMENTX_WEBHOOK_SECRET is not set.');

            return self::FAILURE;
        }

        $rawBody = $this->readOrBuildWebhookBody();

        if ($rawBody === null) {
            return self::FAILURE;
        }

        $signature = PaymentXSignature::sign($rawBody, $webhookSecret);
        $webhookUrl = rtrim((string) config('app.url'), '/').route('webhooks.paymentx', absolute: false);

        if ($this->option('send')) {
            $response = Http::withBody($rawBody, 'application/json')
                ->withHeaders([PaymentXSignature::HEADER => $signature, 'Accept' => 'application/json'])
                ->post($webhookUrl);

            $this->line("HTTP {$response->status()}");
            $this->line($response->body());

            return $response->successful() ? self::SUCCESS : self::FAILURE;
        }

        $this->line($rawBody);
        $this->newLine();
        $this->line("X-PaymentX-Signature: {$signature}");
        $this->newLine();
        $this->line(sprintf(
            "curl -i -X POST %s -H 'Content-Type: application/json' -H 'Accept: application/json' -H '%s: %s' --data-binary %s",
            $webhookUrl,
            PaymentXSignature::HEADER,
            $signature,
            escapeshellarg($rawBody),
        ));

        return self::SUCCESS;
    }

    private function readOrBuildWebhookBody(): ?string
    {
        $filePath = $this->argument('file');

        if (is_string($filePath)) {
            $fileContents = @file_get_contents($filePath);

            if ($fileContents === false) {
                $this->error("Cannot read {$filePath}.");

                return null;
            }

            return $fileContents;
        }

        $walletId = $this->option('wallet');

        if (! is_string($walletId) || $walletId === '') {
            $this->error('Give a JSON file to sign, or --wallet=<wallet id> to build a deposit event.');

            return null;
        }

        return json_encode([
            'eventId' => $this->option('event-id') ?: 'evt-'.Str::lower(Str::random(12)),
            'eventType' => $this->option('event-type'),
            'data' => [
                'reference' => $this->option('reference') ?: 'DEP-'.now()->format('Y').'-'.Str::upper(Str::random(8)),
                'walletId' => $walletId,
                'amount' => (int) $this->option('amount'),
                'currency' => $this->option('currency'),
                'status' => $this->option('status'),
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
