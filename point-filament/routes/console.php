<?php

use App\Services\Platform\PlatformLink;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Daily cheque maturity reminders (T+1) — SRS §A6
Schedule::command('cheques:send-reminders')->dailyAt('08:00');

// Transition PENDING cheques past their maturity date to DUE status
Schedule::command('cheques:mark-due')->dailyAt('01:00');

// Flip stock batches past their expiry_date to "expired" so FEFO allocation and
// sales correctly stop offering them — previously only runnable by hand.
Schedule::command('batches:flag-expired')->dailyAt('00:30');

// Expire credit notes past their expiry date
Schedule::command('credit-notes:expire')->dailyAt('01:15')->withoutOverlapping();
Schedule::command('expenses:generate-recurring')->dailyAt('01:20')->withoutOverlapping();

// Expire loyalty points past their validity date
Schedule::command('loyalty:expire-points')->dailyAt('01:30')->withoutOverlapping();

// Re-evaluate loyalty tiers (for manual corrections or threshold edits)
Schedule::command('loyalty:evaluate-tiers')->dailyAt('01:45')->withoutOverlapping();

// Till sales the terminals sent that were stored but never posted (a request
// died between the two). They are safe in queued_sales; this posts them, or
// parks them for a manager, so none waits for someone to notice.
Schedule::command('pos:process-queued-sales')->everyMinute()->withoutOverlapping();

// Weekly, off-peak: delete tenant storage files nothing references anymore
// (replaced logos, deleted products' images, abandoned checkout attachments).
// Never on the test instance: its copied tenants share live's bucket and paths, so
// files uploaded to live since the copy would look unreferenced and be deleted.
Schedule::command('storage:cleanup-orphans --force')->weeklyOn(0, '02:00')
    ->skip(fn (): bool => app(PlatformLink::class)->isPeer());

// Removes data-purge backups past their retention window (90 days by default,
// TENANT_PURGE_RETENTION_DAYS) — they hold customer personal data, so they must
// not pile up. See App\Console\Commands\PruneTenantDataBackups.
Schedule::command('tenant-data:prune-backups')->dailyAt('03:30')->withoutOverlapping();

// Capture daily inventory snapshot at 11:59 PM for historical reporting
Schedule::command('app:capture-inventory-snapshot')->dailyAt('23:59')->timezone('Asia/Colombo')->withoutOverlapping();

Schedule::command('ta:auto-mark-invoices')->dailyAt('00:05')->withoutOverlapping();
