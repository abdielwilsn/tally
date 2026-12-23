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

    public function handle(SimulatedNotificationProvider $provider): int
    {
        $mode = $this->argument('mode');
        $modes = [SimulatedNotificationProvider::UP, SimulatedNotificationProvider::DOWN, SimulatedNotificationProvider::FLAKY];

        if ($mode !== null) {
            if (! in_array($mode, $modes, true)) {
                $this->error('Mode must be one of: '.implode(', ', $modes).'.');

                return self::FAILURE;
            }

            $provider->switchTo($mode, (int) $this->option('failures'));
        }

        $status = $provider->status();
        $this->info("Simulated provider is {$status['mode']}".($status['mode'] === SimulatedNotificationProvider::FLAKY ? " ({$status['remainingFailures']} failure(s) left)." : '.'));

        return self::SUCCESS;
    }
}
