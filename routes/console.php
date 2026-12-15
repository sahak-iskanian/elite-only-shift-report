<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

// Without a key nothing syncs: the app then shows demo data only (demo:seed).
$hasKey = fn (): bool => filled(config('fansapi.key'));

// Every 15 minutes: free change detection, then a paid sync only for accounts that changed (R9, R12).
Schedule::command('sales:sync')->everyFifteenMinutes()->withoutOverlapping(10)->when($hasKey);

// Every hour at :40, between sync cycles: free check of stored totals against fansapi; any account that
// differs (a late sale, a missed refund) gets a full re-read.
Schedule::command('sales:repair')->hourlyAt(40)->withoutOverlapping(30)->when($hasKey);

// Once a day at 09:30 UTC: account names, authentication and scope (KTD8).
Schedule::command('accounts:refresh')->dailyAt('09:30')->withoutOverlapping()->when($hasKey);

// Horizon's throughput graphs.
Schedule::command('horizon:snapshot')->everyFiveMinutes();
