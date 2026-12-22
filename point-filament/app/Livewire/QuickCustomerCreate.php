<?php

namespace App\Livewire;

use App\Filament\Resources\ReturnResource;
use App\Filament\Resources\SalesOrderResource;
use App\Models\Customers\Customer;
use App\Models\Geo\City;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

class QuickCustomerCreate extends Component
{
    #[Locked]
    public string $context;

    public string $business_name = '';

    public string $phone = '';

    public string $nic = '';

    public string $email = '';

    public string $citySearch = '';

    public ?int $city_id = null;

    /**
     * On by default, as on the full customer form: a new customer may buy on
     * credit wherever the business sells on credit (at the till, only while
     * Master Control → POS → "Allow credit sales" is on).
     */
    public bool $allow_credit = true;

    /** Blank or 0 = no limit (unlimited credit). */
    public string $credit_limit = '';

    public function mount(string $context): void
    {
        abort_unless(in_array($context, ['pos', 'pos-checkout', 'sales-order', 'return'], true), 404);

        $this->context = $context;
        $this->authorizeContext();
    }

    public function createCustomer(): void
    {
        $this->authorizeContext();

        $data = $this->validate([
            'business_name' => [$this->context === 'pos-checkout' ? 'nullable' : 'required', 'string', 'max:200'],
            // Capped at what the column will actually take, so two numbers in
            // the box are either saved or refused — never a 500 in the middle
            // of a sale (App\Support\ColumnWidth).
            'phone' => ['required', 'string', 'max:'.Customer::phoneMaxLength()],
            'nic' => ['nullable', 'string', 'max:20'],
            'email' => ['nullable', 'email', 'max:150'],
            'city_id' => ['nullable', 'integer', Rule::exists('cities', 'id')],
            'allow_credit' => ['boolean'],
            'credit_limit' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
        ]);

        $phone = trim($data['phone']);

        $customer = Customer::create([
            'business_name' => trim($data['business_name'] ?? '') ?: ($this->context === 'pos-checkout' ? 'Customer '.$phone : ''),
            'phone' => $phone,
            'nic' => trim($data['nic'] ?? '') ?: null,
            'email' => trim($data['email'] ?? '') ?: null,
            'city_id' => $data['city_id'],
            'is_active' => true,
            'allow_credit' => (bool) $data['allow_credit'],
            // A limit only means something while credit is allowed at all.
            'credit_limit' => $data['allow_credit'] ? round((float) ($data['credit_limit'] ?? 0), 2) : 0,
        ]);

        $this->dispatch(
            match ($this->context) {
                'pos', 'pos-checkout' => 'pos-customer-created',
                'return' => 'return-customer-created',
                default => 'sales-order-customer-created',
            },
            customer: [
                'id' => $customer->id,
                'business_name' => $customer->business_name,
                'phone' => $customer->phone,
                'nic' => $customer->nic,
            ],
        );
        $this->dispatch('quick-customer-saved');
        $this->reset('business_name', 'phone', 'nic', 'email', 'citySearch', 'city_id', 'allow_credit', 'credit_limit');

        Notification::make()->title('Customer created successfully')->success()->send();
    }

    private function authorizeContext(): void
    {
        abort_unless(
            match ($this->context) {
                'pos', 'pos-checkout' => Auth::user()?->hasPermissionTo('pos.access') ?? false,
                'return' => ReturnResource::canCreate(),
                default => SalesOrderResource::canCreate(),
            },
            403,
        );
    }

    public function render()
    {
        $cities = trim($this->citySearch) !== ''
            ? City::query()->where('name', 'like', '%'.trim($this->citySearch).'%')
                ->orderBy('name')->limit(20)->pluck('name', 'id')
            : collect();

        return view('livewire.quick-customer-create', ['cities' => $cities]);
    }
}
