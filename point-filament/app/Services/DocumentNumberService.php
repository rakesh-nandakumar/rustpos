<?php

namespace App\Services;

use App\Models\Lookups\DocumentSequence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Concurrency-safe document numbering.
 *
 * Replaces unsafe `max(id)+1` patterns. Uses a row-locked counter table so two
 * concurrent transactions always receive distinct numbers — works on MySQL 8
 * (InnoDB), SQLite (no-op lockForUpdate, single-writer model), and Postgres.
 *
 * Year-scoped sequences (invoice, return, credit_note, damage, sales_order,
 * return_grn) use
 * the storage key "{kind}:{year}". Global counters (transaction, claim, grn,
 * supplier_document, sales_rep) use just "{kind}".
 *
 * Format tokens:
 *   {year}       → current 4-digit year
 *   {seq}        → raw integer
 *   {seq:N}      → zero-padded to N digits
 */
class DocumentNumberService
{
    /**
     * Format presets keyed by kind. The "year_scoped" flag governs whether the
     * sequence resets each year. Callers can pass an override format if needed
     * (e.g. tenant-customised prefixes).
     */
    public const PRESETS = [
        'supplier_payment' => ['format' => 'SP-{year}{seq:5}', 'year_scoped' => true],
        'invoice' => ['format' => 'I{yy}{mm}{seq:6}',      'month_scoped' => true],
        'return' => ['format' => 'RTN-{year}{seq:5}',    'year_scoped' => true],
        'repair' => ['format' => 'RPR-{year}{seq:5}',    'year_scoped' => true],
        'credit_note' => ['format' => 'CN-{year}{seq:5}',     'year_scoped' => true],
        'damage' => ['format' => 'DMG-{year}{seq:5}',    'year_scoped' => true],
        'sales_order' => ['format' => 'SO-{year}{seq:5}',     'year_scoped' => true],
        'quotation' => ['format' => 'QT-{year}{seq:6}', 'year_scoped' => true],
        'purchase_order' => ['format' => 'PO-{year}{seq:5}',    'year_scoped' => true],
        'batch' => ['format' => 'BATCH-{seq:6}',         'year_scoped' => false],
        'transaction' => ['format' => 'TRN-{seq:6}',          'year_scoped' => false],
        'claim' => ['format' => 'CLM-{seq:6}',          'year_scoped' => false],
        'grn' => ['format' => 'DOC-{seq:5}',          'year_scoped' => false],
        'return_grn' => ['format' => 'RGRN-{year}{seq:5}',   'year_scoped' => true],
        'grn_reference' => ['format' => 'GRN-{seq:5}',          'year_scoped' => false],
        'supplier_document' => ['format' => 'DOC-{seq:5}',          'year_scoped' => false],
        'sales_rep' => ['format' => 'REP-{seq:4}',          'year_scoped' => false],
        'till' => ['format' => 'TILL-{seq:5}',         'year_scoped' => false],
        'card_machine' => ['format' => 'CM-{seq:4}',           'year_scoped' => false],
        'card_settlement' => ['format' => 'CMS-{year}{seq:5}', 'year_scoped' => true],
        'held_sale' => ['format' => 'H-{seq:6}',          'year_scoped' => false],
        // Shelf/stock labels the shop prints itself. Never year-scoped: a label
        // stays stuck to its stock across a new year, and the prefix must match
        // BarcodeLabel::CODE_PREFIX — the terminal recognises a label scan by it.
        'barcode_label' => ['format' => 'LBL-{seq:8}',       'year_scoped' => false],
        // Supplier Code. The same shape as the VISVAM supplier master (SUP0001),
        // so a new supplier continues after the imported ones.
        'supplier' => ['format' => 'SUP{seq:4}',            'year_scoped' => false],
    ];

    /**
     * Maps each kind to the [table, column] that stores its already-issued
     * numbers. Used to initialise a fresh counter (or resync a drifted one)
     * from existing data instead of restarting at 1 — which would collide with
     * seeded/imported documents.
     *
     * @var array<string,array{0:string,1:string}>
     */
    private const SOURCES = [
        'supplier_payment' => ['supplier_payments', 'payment_number'],
        'invoice' => ['invoices', 'invoice_number'],
        'quotation' => ['quotations', 'quotation_number'],
        'return' => ['returns', 'return_number'],
        'repair' => ['repairs', 'repair_number'],
        'credit_note' => ['credit_notes', 'cn_number'],
        'damage' => ['damages', 'damage_number'],
        'transaction' => ['transactions', 'transaction_number'],
        'claim' => ['transaction_claims', 'claim_number'],
        'grn' => ['grns', 'grn_number'],
        // The GRN Number: typed or issued. Only the ones in its own GRN-00001
        // shape count, so a typed "BOOK-77" does not make the next one GRN-00078.
        'grn_reference' => ['grns', 'reference', 'GRN-'],
        'return_grn' => ['return_grns', 'return_grn_number'],
        'supplier_document' => ['supplier_documents', 'document_number'],
        'purchase_order' => ['purchase_orders', 'po_number'],
        // Was missing entirely: highestIssued('batch') fell through the
        // isset(PRESETS[$kind], SOURCES[$kind]) guard below and silently
        // returned 0 no matter how many batches already existed. That made
        // the "safe to delete the counter row, next() self-heals from the
        // highest number on file" guarantee a data purge's restart-numbering
        // relies on (PurgeNumbering) false specifically for batches:
        // deleting the counter (a purge, or simply the first call for a
        // tenant) restarted
        // numbering at BATCH-000001 regardless of what was still on file,
        // colliding with any surviving stock_batches row — the exact
        // "Duplicate entry '...-BATCH-000002' for key
        // stock_batches_tenant_id_internal_batch_number_unique" failure this
        // fixes.
        'batch' => ['stock_batches', 'internal_batch_number'],
        'held_sale' => ['held_sales', 'reference'],
        'sales_order' => ['sales_orders', 'order_number'],
        'till' => ['tills', 'identifier'],
        'card_machine' => ['card_machines', 'identifier'],
        'card_settlement' => ['card_machine_settlements', 'settlement_number'],
        'barcode_label' => ['barcode_labels', 'code'],
        'supplier' => ['suppliers', 'code'],
    ];

    /**
     * Generate the next number for a kind.
     *
     * @param  string  $kind  one of the keys in PRESETS
     * @param  string|null  $formatOverride  custom format with the {year}/{seq:N} tokens
     * @param  bool|null  $yearScopedOverride  override the preset's scoping flag
     */
    public function next(string $kind, ?string $formatOverride = null, ?bool $yearScopedOverride = null, ?bool $monthScopedOverride = null): string
    {
        if (! isset(self::PRESETS[$kind])) {
            throw new InvalidArgumentException("Unknown document kind: {$kind}");
        }

        $preset = self::PRESETS[$kind];
        $format = $formatOverride ?? $preset['format'];
        $yearScoped = $yearScopedOverride ?? ($preset['year_scoped'] ?? false);
        $monthScoped = $monthScopedOverride ?? ($preset['month_scoped'] ?? false);

        $year = now()->year;
        $month = now()->month;
        $key = $monthScoped ? "{$kind}:".substr((string) $year, -2).str_pad((string) $month, 2, '0', STR_PAD_LEFT) : ($yearScoped ? "{$kind}:{$year}" : $kind);

        $value = DB::transaction(function () use ($key, $kind) {
            $row = DocumentSequence::query()
                ->where('sequence_key', $key)
                ->lockForUpdate()
                ->first();

            $highest = $this->highestIssued($kind);
            $target = $highest + 1;

            if (! $row) {
                // First write under this key — race-safe via UNIQUE constraint.
                // Seed from the highest already-issued number so we never restart
                // at 1 and collide with seeded/imported documents.
                $row = DocumentSequence::create([
                    'sequence_key' => $key,
                    'next_value' => $target,
                ]);
            } elseif ($row->next_value < $target) {
                // Counter drifted behind already-issued records — advance it to target
                $row->update(['next_value' => $target]);
            }

            $current = (int) $row->next_value;
            $row->update(['next_value' => $current + 1]);

            return $current;
        });

        return $this->formatNumber($format, $value, $year, $month);
    }

    /**
     * Peek at the next value without consuming it. Useful for previews and tests.
     * Not safe for production numbering (no lock).
     */
    public function peek(string $kind): int
    {
        if (! isset(self::PRESETS[$kind])) {
            throw new InvalidArgumentException("Unknown document kind: {$kind}");
        }

        $preset = self::PRESETS[$kind];
        $key = ($preset['month_scoped'] ?? false) ? "{$kind}:".substr((string) now()->year, -2).str_pad(now()->month, 2, '0', STR_PAD_LEFT) : (($preset['year_scoped'] ?? false) ? "{$kind}:".now()->year : $kind);

        return (int) (DocumentSequence::where('sequence_key', $key)->value('next_value') ?? 1);
    }

    /**
     * The number next() would issue now, formatted, without using it up — for a
     * form to suggest (e.g. the GRN Number's placeholder). Another user may
     * take it first, so it is only ever a suggestion: never save it as issued.
     */
    public function preview(string $kind): string
    {
        $value = max($this->peek($kind), $this->highestIssued($kind) + 1);

        return $this->formatNumber(self::PRESETS[$kind]['format'], $value, now()->year, now()->month);
    }

    /**
     * Highest sequence value already used by issued documents of this kind,
     * read straight from the persisted numbers. Year-scoped kinds only consider
     * the current year. Returns 0 when the kind is unmapped or no rows exist.
     */
    public function highestIssued(string $kind): int
    {
        if (! isset(self::PRESETS[$kind], self::SOURCES[$kind])) {
            return 0;
        }

        [$table, $column] = self::SOURCES[$kind];
        $prefix = self::SOURCES[$kind][2] ?? null;
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return 0;
        }

        $preset = self::PRESETS[$kind];
        $width = $this->seqWidth($preset['format']);

        $query = DB::table($table)->whereNotNull($column)
            ->when($prefix !== null, fn ($q) => $q->where($column, 'like', addcslashes((string) $prefix, '%_\\').'%'));

        // Per-tenant high-water mark: each tenant numbers its own documents.
        $tenantId = app(CurrentContext::class)->tenantId();
        if ($tenantId !== null && Schema::hasColumn($table, 'tenant_id')) {
            $query->where('tenant_id', $tenantId);
        }

        if ($preset['month_scoped'] ?? false) {
            $query->where($column, 'like', '%'.substr((string) now()->year, -2).str_pad(now()->month, 2, '0', STR_PAD_LEFT).'%');
        } elseif ($preset['year_scoped'] ?? false) {
            $query->where($column, 'like', '%'.now()->year.'%');
        }

        $max = 0;
        foreach ($query->pluck($column) as $number) {
            $digits = preg_replace('/\D/', '', (string) $number);
            if ($digits === '' || $digits === null) {
                continue;
            }
            // The trailing {seq:N} digits hold the counter; slice them off the end.
            $seq = ($width > 0 && strlen($digits) > $width) ? substr($digits, -$width) : $digits;
            $max = max($max, (int) $seq);
        }

        return $max;
    }

    /**
     * Repair drifted or missing counters by advancing each to at least the
     * highest number already issued + 1. Never lowers a counter, so it is safe
     * to run repeatedly.
     *
     * @return array<string,int> changed sequence_key => new next_value
     */
    public function resync(): array
    {
        $changed = [];

        foreach (array_keys(self::SOURCES) as $kind) {
            $preset = self::PRESETS[$kind];
            if ($preset['month_scoped'] ?? false) {
                $key = "{$kind}:".substr((string) now()->year, -2).str_pad(now()->month, 2, '0', STR_PAD_LEFT);
            } else {
                $key = $preset['year_scoped'] ? "{$kind}:".now()->year : $kind;
            }
            $target = $this->highestIssued($kind) + 1;

            $current = (int) (DocumentSequence::query()->where('sequence_key', $key)->value('next_value') ?? 0);

            if ($target > $current) {
                DocumentSequence::query()->updateOrCreate(
                    ['sequence_key' => $key],
                    ['next_value' => $target],
                );
                $changed[$key] = $target;
            }
        }

        return $changed;
    }

    /**
     * Split an issued number into the part that stays fixed (prefix and year/month)
     * and its running counter, using the kind's preset format —
     * "I2611000012" → prefix "I2611", number 12, width 6. Null when the
     * value was not issued in that format (an imported or hand-typed code).
     *
     * @return array{prefix: string, number: int, width: int}|null
     */
    public static function parse(string $kind, string $value): ?array
    {
        $format = self::PRESETS[$kind]['format'] ?? null;

        if ($format === null || ! preg_match('/\{seq(?::(\d+))?\}$/', $format, $seq)) {
            return null;
        }

        $width = isset($seq[1]) ? (int) $seq[1] : 0;
        $head = substr($format, 0, -strlen($seq[0]));
        $head = str_replace(['\{year\}', '\{yy\}', '\{mm\}'], ['\d{4}', '\d{2}', '\d{2}'], preg_quote($head, '/'));
        $pattern = '/^('.$head.')(\d{'.max(1, $width).',})$/';

        if (! preg_match($pattern, $value, $m)) {
            return null;
        }

        return ['prefix' => $m[1], 'number' => (int) $m[2], 'width' => $width];
    }

    /**
     * Extract the zero-pad width N from a {seq:N} token (0 when unpadded).
     */
    private function seqWidth(string $format): int
    {
        return preg_match('/\{seq:(\d+)\}/', $format, $m) ? (int) $m[1] : 0;
    }

    /**
     * Apply the {year}, {yy}, {mm} and {seq[:N]} substitutions.
     */
    protected function formatNumber(string $format, int $value, int $year, int $month): string
    {
        $out = str_replace('{year}', (string) $year, $format);
        $out = str_replace('{yy}', substr((string) $year, -2), $out);
        $out = str_replace('{mm}', str_pad((string) $month, 2, '0', STR_PAD_LEFT), $out);

        $out = preg_replace_callback('/\{seq(?::(\d+))?\}/', function ($m) use ($value) {
            $pad = isset($m[1]) ? (int) $m[1] : 0;

            return $pad > 0 ? str_pad((string) $value, $pad, '0', STR_PAD_LEFT) : (string) $value;
        }, $out);

        return $out;
    }
}
