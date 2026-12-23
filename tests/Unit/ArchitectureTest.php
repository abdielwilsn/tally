<?php

/*
|--------------------------------------------------------------------------
| Module boundaries
|--------------------------------------------------------------------------
|
| The application is a modular monolith. Modules live in app/Modules and
| depend on each other in one direction only:
|
|   Ledger     the double-entry engine: knows accounts and IDs, nothing else
|   Customers  knows nothing about other modules
|   Wallets    -> Customers, Ledger (opens each wallet's ledger account)
|   Webhooks   receives and records events: knows no other module
|   Transfers  -> Wallets, Ledger, Notifications
|   Deposits   -> Wallets, Ledger, Notifications, Webhooks (handles deposit events)
|   Reconciliation      -> reads every module's tables through SQL, read-only
|
| Only the Ledger module may move money: Transfers and Deposits validate
| their own business rules and then hand off to the Ledger.
|
*/

arch('php preset')->preset()->php();

arch('security preset')->preset()->security();

arch('configuration is only read through config()')
    ->expect('env')
    ->not->toBeUsed()
    ->ignoring('config');

arch('lower-level modules never depend on higher-level ones')
    ->expect([
        'App\Modules\Customers',
        'App\Modules\Wallets',
        'App\Modules\Ledger',
    ])
    ->not->toUse([
        'App\Modules\Transfers',
        'App\Modules\Deposits',
        'App\Modules\Notifications',
        'App\Modules\Reconciliation',
        'App\Modules\Webhooks',
    ]);

arch('customers know nothing about wallets or the ledger')
    ->expect('App\Modules\Customers')
    ->not->toUse(['App\Modules\Wallets', 'App\Modules\Ledger']);

arch('the ledger knows nothing about customers or wallets')
    ->expect('App\Modules\Ledger')
    ->not->toUse(['App\Modules\Customers', 'App\Modules\Wallets']);

arch('webhooks know nothing about the modules that handle their events')
    ->expect('App\Modules\Webhooks')
    ->not->toUse([
        'App\Modules\Customers',
        'App\Modules\Wallets',
        'App\Modules\Ledger',
        'App\Modules\Transfers',
        'App\Modules\Deposits',
        'App\Modules\Notifications',
        'App\Modules\Reconciliation',
    ]);

arch('transfers and deposits are independent of each other')
    ->expect('App\Modules\Transfers')
    ->not->toUse(['App\Modules\Deposits', 'App\Modules\Webhooks'])
    ->and('App\Modules\Deposits')
    ->not->toUse('App\Modules\Transfers');

arch('notifications never touch the ledger or money-moving modules')
    ->expect('App\Modules\Notifications')
    ->not->toUse([
        'App\Modules\Ledger\LedgerPoster',
        'App\Modules\Transfers',
        'App\Modules\Deposits',
        'App\Modules\Webhooks',
    ]);

arch('only transfers and deposits may post to the ledger')
    ->expect('App\Modules\Ledger\LedgerPoster')
    ->toOnlyBeUsedIn([
        'App\Modules\Ledger',
        'App\Modules\Transfers',
        'App\Modules\Deposits',
    ]);

arch('reconciliation is read-only')
    ->expect('App\Modules\Reconciliation')
    ->not->toUse([
        'App\Modules\Ledger\LedgerPoster',
        'App\Modules\Transfers\Actions',
        'App\Modules\Deposits\Actions',
        'App\Modules\Webhooks\Actions',
    ]);

arch('a module\'s HTTP layer is private to that module')
    ->expect('App\Modules\Customers\Http')->toOnlyBeUsedIn('App\Modules\Customers')
    ->and('App\Modules\Wallets\Http')->toOnlyBeUsedIn('App\Modules\Wallets')
    ->and('App\Modules\Ledger\Http')->toOnlyBeUsedIn('App\Modules\Ledger')
    ->and('App\Modules\Transfers\Http')->toOnlyBeUsedIn('App\Modules\Transfers')
    ->and('App\Modules\Deposits\Http')->toOnlyBeUsedIn('App\Modules\Deposits')
    ->and('App\Modules\Webhooks\Http')->toOnlyBeUsedIn('App\Modules\Webhooks');

arch('controllers and commands leave queries and money to actions')
    ->expect([
        'App\Modules\Customers\Http\Controllers',
        'App\Modules\Wallets\Http\Controllers',
        'App\Modules\Transfers\Http\Controllers',
        'App\Modules\Webhooks\Http\Controllers',
        'App\Modules\Webhooks\Console',
        'App\Modules\Notifications\Console',
        'App\Modules\Reconciliation\Console',
    ])
    ->not->toUse([
        'Illuminate\Support\Facades\DB',
        'App\Modules\Ledger\LedgerPoster',
    ]);

arch('commands do not query models themselves')
    ->expect([
        'App\Modules\Webhooks\Console',
        'App\Modules\Notifications\Console',
        'App\Modules\Reconciliation\Console',
    ])
    ->not->toUse([
        'App\Modules\Webhooks\Models',
        'App\Modules\Deposits\Models',
        'App\Modules\Notifications\Models',
        'App\Modules\Ledger\Models',
        'App\Modules\Transfers\Models',
        'App\Modules\Wallets\Models',
    ]);

arch('actions do not depend on the HTTP layer')
    ->expect('App\Modules')
    ->not->toUse('Illuminate\Http\Request')
    ->ignoring([
        'App\Modules\Customers\Http',
        'App\Modules\Wallets\Http',
        'App\Modules\Ledger\Http',
        'App\Modules\Transfers\Http',
        'App\Modules\Deposits\Http',
        'App\Modules\Webhooks\Http',
    ]);
