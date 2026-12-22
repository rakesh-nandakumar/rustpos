<?php

namespace App\Filament\Resources\VoucherResource\Pages;

use App\Filament\Resources\VoucherResource;
use App\Models\Lookups\VoucherType;
use App\Models\Vouchers\Voucher;
use App\Services\AuditLog;
use App\Services\VoucherService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Filament\Resources\Pages\EditRecord;

class EditVoucher extends EditRecord
{
    protected static string $resource = VoucherResource::class;

    protected function handleRecordUpdate(Model $record, array $data): Voucher
    {
        if (filled($data['branch_id'] ?? null)) {
            VoucherResource::assertBranchAccessible((int) $data['branch_id']);
        }

        $voucherType = VoucherType::findOrFail($data['voucher_type_id']);

        $code = VoucherService::normaliseCode($data['code'] ?? null) ?? '';
        if ($code === '') {
            do {
                $code = 'V-'.Str::upper(Str::random(8));
            } while (app(VoucherService::class)->codeExists($code));
        }

        $record->update([
            'code' => $code,
            'name' => $voucherType->name,
            'voucher_type_id' => $voucherType->id,
            'discount_type_id' => $data['discount_type_id'] ?? null,
            'discount_value' => $data['discount_value'] ?? 0,
            'initial_balance' => $voucherType->is_balance_based ? ($data['initial_balance'] ?? 0) : null,
            'remaining_balance' => $voucherType->is_balance_based
                ? ($record->remaining_balance ?? $data['initial_balance'] ?? 0)
                : null,
            'minimum_purchase' => $data['minimum_purchase'] ?? 0,
            'maximum_discount' => $data['maximum_discount'] ?? null,
            'usage_limit' => $data['usage_limit'] ?? null,
            'is_partial_redemption' => $data['is_partial_redemption'] ?? false,
            'is_stackable' => $data['is_stackable'] ?? false,
            'is_active' => $data['is_active'] ?? true,
            'customer_id' => $data['customer_id'] ?? null,
            'branch_id' => $data['branch_id'] ?? null,
            'valid_from' => $data['valid_from'] ?? null,
            'valid_until' => $data['valid_until'] ?? null,
            'notes' => $data['notes'] ?? null,
        ]);

        return $record->refresh();
    }

    protected function getRedirectUrl(): string
    {
        return VoucherResource::getUrl('index');
    }

    protected function afterSave(): void
    {
        AuditLog::record('voucher.updated', $this->record, ['code' => $this->record->code]);
    }
}
