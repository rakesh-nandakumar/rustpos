<?php

namespace App\Filament\Resources\LoyaltyProgramResource\Pages;

use App\Filament\Resources\LoyaltyProgramResource;
use App\Models\Loyalty\LoyaltyProgram;
use App\Services\AuditLog;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Edit loyalty program with tier relationship handling and overlapping program validation.
 */
class EditLoyaltyProgram extends EditRecord
{
    protected static string $resource = LoyaltyProgramResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var LoyaltyProgram $program */
        $program = $record;

        // Validate no overlapping active programs
        if ($data['is_active'] ?? false) {
            $overlapping = LoyaltyProgram::where('is_active', true)
                ->where('id', '!=', $program->id)
                ->where(function ($q) use ($data) {
                    $q->whereNull('started_at')->orWhere('started_at', '<=', $data['ended_at'] ?? now()->toDateString());
                    $q->whereNull('ended_at')->orWhere('ended_at', '>=', $data['started_at'] ?? now()->toDateString());
                })
                ->exists();

            if ($overlapping) {
                throw ValidationException::withMessages([
                    'is_active' => 'Another active program overlaps with this date range. Only one program can be active at a time.',
                ]);
            }
        }

        DB::transaction(function () use ($data, $program): void {
            $program->update([
                'name' => $data['name'],
                'base_earn_rate' => $data['base_earn_rate'],
                'redemption_rate' => $data['redemption_rate'],
                'minimum_purchase_to_earn' => $data['minimum_purchase_to_earn'] ?? 0,
                'minimum_points_to_redeem' => $data['minimum_points_to_redeem'] ?? 0,
                'points_validity_days' => $data['points_validity_days'] ?? null,
                'earn_trigger' => $data['earn_trigger'] ?? LoyaltyProgram::TRIGGER_PAID,
                'started_at' => $data['started_at'] ?? null,
                'ended_at' => $data['ended_at'] ?? null,
                'is_active' => $data['is_active'] ?? true,
            ]);

            // Tiers are now handled by the relationship-bound repeater, no manual handling needed

            AuditLog::record('loyalty_program.updated', $program, ['name' => $program->name]);
        });

        return $program->refresh();
    }

    protected function getRedirectUrl(): string
    {
        return LoyaltyProgramResource::getUrl('index');
    }
}
