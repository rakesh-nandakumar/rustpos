<?php

namespace App\Models\Cheques;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToTenant;
use App\Services\CurrentContext;
use App\Support\Cheque\SriLankanBanks;
use App\Support\Invoice\InvoiceBusiness;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A bank account cheques are written on, and how this business's printer takes
 * that bank's leaf. See the 2026_12_16_000003 migration.
 */
class ChequeAccount extends Model
{
    use Auditable, BelongsToTenant;

    public const MODULE = 'cheque_accounts';

    /** The parts of a cheque that can be nudged on their own. */
    public const FIELDS = ['date' => 'Date', 'payee' => 'Pay', 'words' => 'Amount in words', 'amount' => 'Amount (Rs.)'];

    /**
     * How the leaf goes into the printer. The key decides the page the browser
     * is asked to print and where on it the cheque lands (see feedPage() in
     * resources/js/cheque-writer.js).
     */
    public const FEEDS = [
        'cheque' => 'Cheque-size paper, long edge first',
        'cheque_turned' => 'Cheque-size paper, short edge first',
        'a4_turned_center' => 'A4 setting: short edge first, middle of the tray',
        'a4_turned_left' => 'A4 setting: short edge first, against the left guide',
        'a4_wide_center' => 'A4 setting: long edge first, middle of the tray',
        'a4_wide_left' => 'A4 setting: long edge first, against the left guide',
    ];

    protected $fillable = [
        'bank_key', 'bank_name', 'branch_name', 'account_number', 'account_name', 'seal_text',
        'last_cheque_number', 'century_printed', 'feed', 'offset_x', 'offset_y', 'field_offsets', 'is_active',
    ];

    protected $attributes = ['feed' => 'cheque', 'offset_x' => 0, 'offset_y' => 0, 'is_active' => true];

    protected function casts(): array
    {
        return [
            'century_printed' => 'boolean',
            'is_active' => 'boolean',
            'offset_x' => 'float',
            'offset_y' => 'float',
            'field_offsets' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $account): void {
            $account->account_number = trim((string) $account->account_number);
            // A listed bank is always called what the list calls it.
            if ($account->bank_key !== SriLankanBanks::OTHER) {
                $account->bank_name = SriLankanBanks::name((string) $account->bank_key);
            }
        });
    }

    public function cheques(): HasMany
    {
        return $this->hasMany(Cheque::class);
    }

    /** "1520025153 · Commercial Bank · Badulla" */
    public function label(): string
    {
        $bank = $this->bank_key === SriLankanBanks::OTHER ? $this->bank_name : SriLankanBanks::shortName($this->bank_key);

        return collect([$this->account_number, $bank, $this->branch_name])->filter()->implode(' · ');
    }

    /** What the company seal says: the account's own wording, or "For <business>". */
    public function sealText(): string
    {
        return filled($this->seal_text) ? (string) $this->seal_text : self::defaultSeal();
    }

    public static function defaultSeal(): string
    {
        $tenant = app(CurrentContext::class)->tenant();

        return 'For '.InvoiceBusiness::forTenant($tenant)->displayName($tenant?->name);
    }

    /** The number after the last one printed, with its leading zeros kept. */
    public function nextChequeNumber(): string
    {
        $last = (string) $this->last_cheque_number;

        return ctype_digit($last) ? str_pad((string) ((int) $last + 1), strlen($last), '0', STR_PAD_LEFT) : '';
    }

    /** @return array<string, array{x: float, y: float}> */
    public function nudges(): array
    {
        $nudges = [];
        foreach (array_keys(self::FIELDS) as $field) {
            $nudges[$field] = [
                'x' => (float) ($this->field_offsets[$field]['x'] ?? 0),
                'y' => (float) ($this->field_offsets[$field]['y'] ?? 0),
            ];
        }

        return $nudges;
    }

    /**
     * The account in the shape the Write Cheque page and the print page read.
     *
     * @return array<string, mixed>
     */
    public function forBrowser(): array
    {
        return [
            'id' => $this->id,
            'bank_key' => $this->bank_key,
            'bank_name' => $this->bank_name,
            'branch_name' => (string) $this->branch_name,
            'account_number' => $this->account_number,
            'label' => $this->label(),
            'seal_text' => $this->sealText(),
            'last_number' => (string) $this->last_cheque_number,
            'next_number' => $this->nextChequeNumber(),
            'century_printed' => (bool) $this->century_printed,
            'feed' => isset(self::FEEDS[$this->feed]) ? $this->feed : 'cheque',
            'offset_x' => (float) $this->offset_x,
            'offset_y' => (float) $this->offset_y,
            'nudges' => $this->nudges(),
        ];
    }
}
