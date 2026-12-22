<?php

namespace App\Console\Commands;

use App\Services\TAAutoMarkingService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class AutoMarkTaInvoices extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'ta:auto-mark-invoices {--date= : The date to process (YYYY-MM-DD). Defaults to today.}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Automatically mark invoices as TA based on daily sales thresholds';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $date = $this->option('date') 
            ? Carbon::parse($this->option('date')) 
            : Carbon::now();

        $this->info("Processing automatic TA marking for: {$date->toDateString()}");

        $service = app(TAAutoMarkingService::class);
        $result = $service->processAllTenants($date);

        $this->info("Processed {$result['tenants_processed']} tenants");
        $this->info("Marked {$result['total_marked']} invoices as TA");

        return self::SUCCESS;
    }
}
