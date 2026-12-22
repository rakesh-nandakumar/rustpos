<?php

namespace App\Filament\Actions;

use App\Filament\Support\Perm;
use App\Models\Customers\Customer;
use App\Services\LoyaltyService;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;

/**
 * Reusable action for adjusting loyalty points, extracted from LoyaltyBalanceResource.
 * Can be used in both LoyaltyBalanceResource and ViewCustomer.
 */
class AdjustLoyaltyPointsAction extends Action
{
    protected ?Customer $customer = null;
    protected $customerResolver = null;

    public static function make(?string $name = null): static
    {
        $action = parent::make($name ?? 'adjust_loyalty_points');
        $action->label('Adjust points')
            ->visible(fn () => Perm::can('isms_loyalty', 'manage'))
            ->modalHeading('Adjust Loyalty Points')
            ->modalDescription('Add or remove points from this customer\'s balance.')
            ->schema([
                TextInput::make('points')
                    ->numeric()
                    ->required()
                    ->label('Points')
                    ->helperText('How many points to add (positive) or take away (negative, e.g. -50).'),
                TextInput::make('description')
                    ->required()
                    ->maxLength(255)
                    ->label('Reason')
                    ->helperText('Why the adjustment is being made — it is stored with the change so you can look it up later.'),
            ])
            ->action(function (array $data) {
                $customer = $this->customerResolver ? value($this->customerResolver) : $this->customer;
                
                if (! $customer) {
                    Notification::make()->title('No customer selected.')->danger()->send();
                    return;
                }

                app(LoyaltyService::class)->adjust(
                    $customer,
                    (float) $data['points'],
                    $data['description'],
                );

                Notification::make()->title('Loyalty points adjusted.')->success()->send();
            });
        
        return $action;
    }

    public function customer(Customer|callable $customer): static
    {
        if (is_callable($customer)) {
            $this->customerResolver = $customer;
        } else {
            $this->customer = $customer;
        }
        return $this;
    }
}
