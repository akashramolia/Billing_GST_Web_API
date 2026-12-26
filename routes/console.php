<?php

declare(strict_types=1);

use App\Domain\TallySync\SyncRunner;
use App\Domain\WhatsApp\Reminders;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
| Runs from one Hostinger cron line: `* * * * * php ~/billing_app/artisan schedule:run` (T-006).
| Hostinger disables proc_open, so Schedule::command() (which starts a child process) fails.
| Every task is a closure that calls Artisan in the same process instead.
| The DB dump runs from its own cron: deploy/hostinger-backup.sh (mysqldump needs a shell).
| No supervisor on shared hosting, so the queue is drained by the scheduler.
*/

$task = function (string $name, string $command, array $args = []) {
    return Schedule::call(fn () => Artisan::call($command, $args))->name($name)->withoutOverlapping(30);
};

$task('queue-work', 'queue:work', ['--stop-when-empty' => true, '--max-time' => 50, '--tries' => 3])->everyMinute();
// Entries read from Tally that are still to be saved (module 24).
Schedule::call(fn () => app(SyncRunner::class)->runDue(20))->name('tally-sync')->withoutOverlapping(5)->everyMinute();
// WhatsApp payment reminders of companies that switched them on (module 33).
Schedule::call(fn () => app(Reminders::class)->runDue())->name('whatsapp-reminders')->withoutOverlapping(60)->dailyAt((string) config('whatsapp.reminder_time'));
$task('purge-deleted-accounts', 'billing:purge-deleted-accounts')->dailyAt('02:30');
$task('backup-files', 'backup:run', ['--only-files' => true, '--disable-notifications' => true])->weeklyOn(0, '01:45');
$task('sanctum-prune', 'sanctum:prune-expired', ['--hours' => 24])->daily();
$task('model-prune', 'model:prune')->daily();
$task('queue-prune-failed', 'queue:prune-failed', ['--hours' => 168])->daily();
