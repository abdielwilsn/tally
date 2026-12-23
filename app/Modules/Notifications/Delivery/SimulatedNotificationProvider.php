<?php

namespace App\Modules\Notifications\Delivery;

use App\Modules\Notifications\Exceptions\NotificationProviderUnavailable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Facades\DB;

/**
 * Stands in for a real notification provider.
 *
 * It keeps its own record of every notification ID it has accepted, the way
 * a real provider would, and counts how many times each ID arrived: a
 * second arrival is acknowledged but not "sent" again. Its availability can
 * be switched at runtime to demonstrate outages and recovery:
 *
 *   up      accept everything
 *   down    refuse everything until switched back
 *   flaky   refuse the next N notifications, then recover on its own
 */
class SimulatedNotificationProvider implements NotificationProvider
{
    private const string MODE_KEY = 'notifications.simulated_provider.mode';

    private const string REMAINING_FAILURES_KEY = 'notifications.simulated_provider.remaining_failures';

    public const string UP = 'up';

    public const string DOWN = 'down';

    public const string FLAKY = 'flaky';

    public function __construct(private Cache $cache) {}

    public function send(string $notificationId, array $payload): void
    {
        $this->refuseIfUnavailable();

        $now = now();

        DB::statement(<<<'SQL'
            INSERT INTO simulated_provider_receipts (notification_id, payload, first_received_at, last_received_at)
            VALUES (?, ?, ?, ?)
            ON CONFLICT (notification_id) DO UPDATE
                SET delivery_count = simulated_provider_receipts.delivery_count + 1,
                    last_received_at = EXCLUDED.last_received_at
            SQL, [$notificationId, json_encode($payload, JSON_THROW_ON_ERROR), $now, $now]);
    }

    /**
     * Switch availability. For "flaky", the next $failuresBeforeRecovery sends are refused.
     */
    public function switchToMode(string $mode, int $failuresBeforeRecovery = 0): void
    {
        $this->cache->forever(self::MODE_KEY, $mode);
        $this->cache->forever(self::REMAINING_FAILURES_KEY, $mode === self::FLAKY ? max(0, $failuresBeforeRecovery) : 0);
    }

    /**
     * @return array{mode: string, remainingFailures: int}
     */
    public function currentStatus(): array
    {
        return [
            'mode' => $this->currentMode(),
            'remainingFailures' => (int) $this->cache->get(self::REMAINING_FAILURES_KEY, 0),
        ];
    }

    private function currentMode(): string
    {
        $storedMode = $this->cache->get(self::MODE_KEY, self::UP);

        return is_string($storedMode) ? $storedMode : self::UP;
    }

    /**
     * @throws NotificationProviderUnavailable
     */
    private function refuseIfUnavailable(): void
    {
        $currentMode = $this->currentMode();

        if ($currentMode === self::DOWN) {
            throw new NotificationProviderUnavailable('Simulated provider outage.');
        }

        if ($currentMode === self::FLAKY) {
            // decrement() is atomic, so concurrent workers never share one remaining failure.
            if ((int) $this->cache->decrement(self::REMAINING_FAILURES_KEY) >= 0) {
                throw new NotificationProviderUnavailable('Simulated temporary provider failure.');
            }

            $this->switchToMode(self::UP);
        }
    }
}
