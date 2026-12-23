<?php

namespace App\Modules\Notifications\Console;

use App\Modules\Notifications\Delivery\SimulatedNotificationProvider;
use Illuminate\Console\Command;

/**
 * Switches the simulated provider between up, down and flaky, to demonstrate
 * outages, retries and recovery against a running worker.
 */
class SwitchSimulatedProvider extends Command
{
    protected $signature = 'notifications:provider
        {mode? : up, down or flaky; omit to show the current mode}
        {--failures=3 : For flaky: how many sends to refuse before recovering}';

    protected $description = 'Show or switch the simulated notification provider\'s availability';

    public function handle(SimulatedNotificationProvider $simulatedProvider): int
    {
        $requestedMode = $this->argument('mode');
        $allowedModes = [SimulatedNotificationProvider::UP, SimulatedNotificationProvider::DOWN, SimulatedNotificationProvider::FLAKY];

        if ($requestedMode !== null) {
            if (! in_array($requestedMode, $allowedModes, true)) {
                $this->error('Mode must be one of: '.implode(', ', $allowedModes).'.');

                return self::FAILURE;
            }

            $simulatedProvider->switchToMode($requestedMode, (int) $this->option('failures'));
        }

        $providerStatus = $simulatedProvider->currentStatus();
        $this->info("Simulated provider is {$providerStatus['mode']}".($providerStatus['mode'] === SimulatedNotificationProvider::FLAKY ? " ({$providerStatus['remainingFailures']} failure(s) left)." : '.'));

        return self::SUCCESS;
    }
}
