<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schedule;

/*
| Runs from one Hostinger cron line: `* * * * * php ~/billing_app/artisan schedule:run` (T-006).
| No supervisor on shared hosting, so the queue is drained by the scheduler.
*/

Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3')->everyMinute()->withoutOverlapping();
Schedule::command('billing:purge-deleted-accounts')->dailyAt('02:30');
Schedule::command('backup:clean')->dailyAt('01:00');
Schedule::command('backup:run --only-db')->dailyAt('01:30');
Schedule::command('backup:run --only-files')->weeklyOn(0, '01:45');
Schedule::command('sanctum:prune-expired --hours=24')->daily();
Schedule::command('model:prune')->daily();
Schedule::command('queue:prune-failed --hours=168')->daily();
