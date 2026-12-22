<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReviewVisvamsInventory extends Command
{
    protected $signature = 'visvams:review {tenant : 13 (main) or 14 (test)} {--limit=100 : Maximum source rows; 0 exports all flagged rows as JSON lines}';

    protected $description = 'Export original VISVAM source rows flagged for review, explicitly scoped to one destination tenant';

    public function handle(): int
    {
        $tenant = (string) $this->argument('tenant');
        $limit = (string) $this->option('limit');
        if (! in_array($tenant, ['13', '14'], true) || ! ctype_digit($limit)) {
            $this->error('Choose tenant 13 or 14 and a non-negative row limit.');

            return self::FAILURE;
        }
        $query = DB::table('visvams_import_rows')->where('tenant_id', (int) $tenant)->where('needs_review', true)->orderBy('id');
        if ((int) $limit > 0) {
            $query->limit((int) $limit);
        }
        foreach ($query->cursor() as $row) {
            $this->line(json_encode([
                'tenant_id' => (int) $row->tenant_id, 'product_id' => (int) $row->product_id,
                'source_file' => $row->source_file, 'source_row' => (int) $row->source_row,
                'flags' => json_decode($row->review_flags, true, 512, JSON_THROW_ON_ERROR),
                'original_data' => json_decode($row->original_data, true, 512, JSON_THROW_ON_ERROR),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        }

        return self::SUCCESS;
    }
}
