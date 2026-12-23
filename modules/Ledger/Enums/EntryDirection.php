<?php

namespace Modules\Ledger\Enums;

enum EntryDirection: string
{
    case Debit = 'debit';
    case Credit = 'credit';
}
