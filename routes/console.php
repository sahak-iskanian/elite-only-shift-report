<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

// Every 15 minutes: free change detection, then a paid sync only for accounts that changed (R9, R12).
Schedule::command('sales:sync')->everyFifteenMinutes()->withoutOverlapping(10);

// Once a day at 09:30 UTC: account names, authentication and scope (KTD8).
Schedule::command('accounts:refresh')->dailyAt('09:30')->withoutOverlapping();

// Horizon's throughput graphs.
Schedule::command('horizon:snapshot')->everyFiveMinutes();
