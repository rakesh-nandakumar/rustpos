<?php

namespace App\Filament\Actions;

use App\Filament\Support\Perm;
use App\Models\Central\TenantSetting;
use App\Services\CurrentContext;
use App\Services\PosSettings;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;

/**
 * The workspace's employee commission settings, at the top of HRIS → Employee
 * Master and HRIS → Employee Invoices: whether commission is given, and the
 * percent of each sale it is. Each sale keeps the rate it was made at, so a
 * change here affects later sales only.
 *
 * Shown while Master Control has employee commission (sale points) on, to
 * those who may edit employees.
 */
class CommissionSettingsAction extends Action
{
    public static function make(?string $name = null): static
    {
        return parent::make($name ?? 'commission_settings')
            ->label(fn (): string => self::summary())
            ->icon(Heroicon::OutlinedReceiptPercent)
            ->color('gray')
            ->visible(fn (): bool => app(PosSettings::class)->employeeCommissionEnabled() && Perm::can('hris_employees', 'edit'))
            ->modalHeading('Commission settings')
            ->modalDescription('The employees on a sale share its commission equally. Each sale keeps the rate it was made at, so a change here affects later sales only.')
            ->modalWidth('md')
            ->modalSubmitActionLabel('Save')
            ->fillForm(function (): array {
                $pos = app(PosSettings::class)->forCurrentTenant();

                return [
                    'given' => (bool) ($pos['employee_commission_given'] ?? TenantSetting::POS_DEFAULTS['employee_commission_given']),
                    'rate' => TenantSetting::commissionRate($pos['employee_commission_rate'] ?? null),
                ];
            })
            ->schema([
                Toggle::make('given')
                    ->label('Give commission')
                    ->live()
                    ->helperText('Off: employees earn sale points only.'),
                TextInput::make('rate')
                    ->label('Commission rate')
                    ->numeric()->minValue(0)->maxValue(100)->step(0.0001)
                    ->suffix('%')
                    ->default(TenantSetting::POS_DEFAULTS['employee_commission_rate'])
                    ->required(fn (Get $get): bool => (bool) $get('given'))
                    ->disabled(fn (Get $get): bool => ! $get('given'))
                    ->dehydrated()
                    ->helperText('A percent of each sale. At 0.05%, a sale of 10,000 earns 5.00.'),
            ])
            ->action(function (array $data): void {
                $tenant = app(CurrentContext::class)->tenant();

                if (! $tenant) {
                    Notification::make()->title('No workspace selected.')->danger()->send();

                    return;
                }

                $tenant->settingsRow()->updateOrCreate([], [
                    'pos_employee_commission_given' => (bool) ($data['given'] ?? false),
                    'pos_employee_commission_rate' => TenantSetting::commissionRate($data['rate'] ?? null),
                ]);
                $tenant->flushEntitlementCache();
                $tenant->unsetRelation('settingsRow');

                Notification::make()->title('Commission settings saved.')->success()->send();
            });
    }

    /** The button's label: what the workspace gives now. */
    private static function summary(): string
    {
        $settings = app(PosSettings::class);

        if (! $settings->employeeCommissionGiven()) {
            return 'Commission: off';
        }

        return 'Commission: '.rtrim(rtrim(number_format(TenantSetting::commissionRate($settings->forCurrentTenant()['employee_commission_rate'] ?? null), 4), '0'), '.').'%';
    }
}
