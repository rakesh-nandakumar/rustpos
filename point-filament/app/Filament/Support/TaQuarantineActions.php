<?php

namespace App\Filament\Support;

use App\Filament\Central\Resources\TenantResource;
use App\Filament\Resources\TAInvoiceResource;
use App\Filament\Resources\TAInvoiceResource\Pages\TillDetails;
use App\Models\Central\Tenant;
use App\Services\AuditLog;
use App\Services\CurrentContext;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;

/**
 * Archived-invoice (TA) quarantine controls.
 *
 * Quarantine treats every account in a tenant as a TA user and hides the
 * archived invoices pages; the per-user `is_ta_user` flags are never rewritten,
 * so releasing returns the tenant to exactly its previous state.
 *
 *  - A tenant's own administrators can QUARANTINE (from the archived invoices
 *    pages) but cannot lift it — they lose access to those pages.
 *  - Master control can quarantine and RELEASE any tenant.
 */
class TaQuarantineActions
{
    /** Tenant side: shown on the archived invoices pages, full administrators only. */
    public static function forTenant(): Action
    {
        return Action::make('quarantine')
            ->label('Quarantine')
            ->icon(Heroicon::OutlinedShieldExclamation)
            ->color('danger')
            ->visible(fn (): bool => static::tenantCanQuarantine())
            ->requiresConfirmation()
            ->modalHeading('Quarantine archived invoices?')
            ->modalDescription('Every account in this workspace will be treated as an archived-invoice user, and the archived invoices pages will be hidden for everyone. Existing user settings are kept, but only master control can release the quarantine.')
            ->modalSubmitActionLabel('Confirm')
            ->action(function ($livewire): void {
                abort_unless(static::tenantCanQuarantine(), 403);

                // The context's own instance, so the rest of this request
                // already sees the quarantine.
                $tenant = app(CurrentContext::class)->tenant();
                $tenant->quarantineTa();

                AuditLog::record('tenant.ta_quarantined', $tenant, ['source' => 'tenant']);

                Notification::make()->title('Archived invoices quarantined.')->success()->send();

                $livewire->redirect(
                    TillDetails::canViewTillDetails() ? TAInvoiceResource::getUrl('index') : filament()->getUrl(),
                );
            });
    }

    /** Master control: quarantine a tenant. */
    public static function quarantine(): Action
    {
        return Action::make('quarantineTa')
            ->label('Quarantine')
            ->icon(Heroicon::OutlinedShieldExclamation)
            ->color('danger')
            ->visible(fn (Tenant $record): bool => ! $record->isTaQuarantined())
            ->requiresConfirmation()
            ->modalHeading('Quarantine archived invoices?')
            ->modalDescription('Every account in this tenant will be treated as an archived-invoice user and the archived invoices pages will be hidden. Individual user settings are kept; release the quarantine to restore the previous state.')
            ->modalSubmitActionLabel('Confirm')
            ->action(function (Tenant $record): void {
                $record->quarantineTa();
                TenantResource::audit($record, 'tenant.ta_quarantined', ['source' => 'master_control']);
                Notification::make()->title("{$record->name} quarantined.")->success()->send();
            });
    }

    /** Master control: lift a tenant's quarantine. */
    public static function release(): Action
    {
        return Action::make('releaseTaQuarantine')
            ->label('Release quarantine')
            ->icon(Heroicon::OutlinedShieldCheck)
            ->color('success')
            ->visible(fn (Tenant $record): bool => $record->isTaQuarantined())
            ->requiresConfirmation()
            ->modalHeading('Release archived-invoice quarantine?')
            ->modalDescription('Brings back the archived invoices pages and each user\'s own archived-invoice setting, exactly as they were before the quarantine.')
            ->modalSubmitActionLabel('Confirm')
            ->action(function (Tenant $record): void {
                $record->releaseTaQuarantine();
                TenantResource::audit($record, 'tenant.ta_quarantine_released', ['source' => 'master_control']);
                Notification::make()->title("{$record->name} released from quarantine.")->success()->send();
            });
    }

    protected static function tenantCanQuarantine(): bool
    {
        $context = app(CurrentContext::class);

        return $context->isTaEnabled()
            && ! $context->isTaQuarantined()
            && (Auth::user()?->isFullAdmin() ?? false);
    }
}
