<?php

/*
|--------------------------------------------------------------------------
| Module boundaries
|--------------------------------------------------------------------------
|
| The application is a modular monolith. Modules live in modules and
| depend on each other in one direction only:
|
|   Ledger     the double-entry engine: knows accounts and IDs, nothing else
|   Customers  knows nothing about other modules
|   Wallets    -> Customers, Ledger (opens each wallet's ledger account)
|   Webhooks   receives and records events: knows no other module
|   Health     says whether the application and database are up: knows no other module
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
        'Modules\Customers',
        'Modules\Wallets',
        'Modules\Ledger',
    ])
    ->not->toUse([
        'Modules\Transfers',
        'Modules\Deposits',
        'Modules\Notifications',
        'Modules\Reconciliation',
        'Modules\Webhooks',
    ]);

arch('customers know nothing about wallets or the ledger')
    ->expect('Modules\Customers')
    ->not->toUse(['Modules\Wallets', 'Modules\Ledger']);

arch('the ledger knows nothing about customers or wallets')
    ->expect('Modules\Ledger')
    ->not->toUse(['Modules\Customers', 'Modules\Wallets']);

arch('webhooks know nothing about the modules that handle their events')
    ->expect('Modules\Webhooks')
    ->not->toUse([
        'Modules\Customers',
        'Modules\Wallets',
        'Modules\Ledger',
        'Modules\Transfers',
        'Modules\Deposits',
        'Modules\Notifications',
        'Modules\Reconciliation',
    ]);

arch('transfers and deposits are independent of each other')
    ->expect('Modules\Transfers')
    ->not->toUse(['Modules\Deposits', 'Modules\Webhooks'])
    ->and('Modules\Deposits')
    ->not->toUse('Modules\Transfers');

arch('notifications never touch the ledger or money-moving modules')
    ->expect('Modules\Notifications')
    ->not->toUse([
        'Modules\Ledger\LedgerPoster',
        'Modules\Transfers',
        'Modules\Deposits',
        'Modules\Webhooks',
    ]);

arch('only transfers and deposits may post to the ledger')
    ->expect('Modules\Ledger\LedgerPoster')
    ->toOnlyBeUsedIn([
        'Modules\Ledger',
        'Modules\Transfers',
        'Modules\Deposits',
    ]);

arch('reconciliation is read-only')
    ->expect('Modules\Reconciliation')
    ->not->toUse([
        'Modules\Ledger\LedgerPoster',
        'Modules\Transfers\Actions',
        'Modules\Deposits\Actions',
        'Modules\Webhooks\Actions',
    ]);

arch('a module\'s HTTP layer is private to that module')
    ->expect('Modules\Customers\Http')->toOnlyBeUsedIn('Modules\Customers')
    ->and('Modules\Wallets\Http')->toOnlyBeUsedIn('Modules\Wallets')
    ->and('Modules\Ledger\Http')->toOnlyBeUsedIn('Modules\Ledger')
    ->and('Modules\Transfers\Http')->toOnlyBeUsedIn('Modules\Transfers')
    ->and('Modules\Deposits\Http')->toOnlyBeUsedIn('Modules\Deposits')
    ->and('Modules\Webhooks\Http')->toOnlyBeUsedIn('Modules\Webhooks')
    ->and('Modules\Health\Http')->toOnlyBeUsedIn('Modules\Health');

arch('controllers and commands leave queries and money to actions')
    ->expect([
        'Modules\Customers\Http\Controllers',
        'Modules\Wallets\Http\Controllers',
        'Modules\Transfers\Http\Controllers',
        'Modules\Webhooks\Http\Controllers',
        'Modules\Health\Http\Controllers',
        'Modules\Webhooks\Console',
        'Modules\Notifications\Console',
        'Modules\Reconciliation\Console',
    ])
    ->not->toUse([
        'Illuminate\Support\Facades\DB',
        'Modules\Ledger\LedgerPoster',
    ]);

arch('commands do not query models themselves')
    ->expect([
        'Modules\Webhooks\Console',
        'Modules\Notifications\Console',
        'Modules\Reconciliation\Console',
    ])
    ->not->toUse([
        'Modules\Webhooks\Models',
        'Modules\Deposits\Models',
        'Modules\Notifications\Models',
        'Modules\Ledger\Models',
        'Modules\Transfers\Models',
        'Modules\Wallets\Models',
    ]);

arch('actions do not depend on the HTTP layer')
    ->expect('Modules')
    ->not->toUse('Illuminate\Http\Request')
    ->ignoring([
        'Modules\Customers\Http',
        'Modules\Wallets\Http',
        'Modules\Ledger\Http',
        'Modules\Transfers\Http',
        'Modules\Deposits\Http',
        'Modules\Webhooks\Http',
        'Modules\Health\Http',
    ]);
