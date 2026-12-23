<?php

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\RefreshDatabaseState;

/**
 * For tests whose data must really be committed, such as concurrency tests
 * that run work in separate PHP processes: RefreshDatabase's per-test
 * transaction is invisible to other connections.
 *
 * Financial tables cannot be truncated (by design), so the schema is
 * rebuilt before each test instead.
 */
trait ResetsCommittedDatabase
{
    protected function setUpResetsCommittedDatabase(): void
    {
        $this->artisan('migrate:fresh', ['--no-interaction' => true]);

        // Any RefreshDatabase test that runs later in this process must not
        // assume the committed rows left behind here are gone.
        $this->beforeApplicationDestroyed(function (): void {
            RefreshDatabaseState::$migrated = false;
        });
    }
}
