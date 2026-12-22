<?php

namespace App\Filament\Central\Resources\InvoiceTemplateResource\Pages;

use App\Filament\Central\Resources\InvoiceTemplateResource;
use App\Models\Central\InvoiceTemplate;
use Filament\Resources\Pages\Page;

class ManageInvoiceTemplate extends Page
{
    protected static string $resource = InvoiceTemplateResource::class;

    protected string $view = 'filament.central.invoice-template.manage';

    public ?InvoiceTemplate $record = null;

    public string $defaultTab = 'a4';
    public string $template2Tab = 'a4';
    public string $template3Tab = 'a4';

    protected $listeners = ['refresh' => '$refresh'];

    public function mount(): void
    {
        $this->record = InvoiceTemplate::first();
    }

    public function setDefaultTab(string $tab): void
    {
        $this->defaultTab = $tab;
    }

    public function setTemplate2Tab(string $tab): void
    {
        $this->template2Tab = $tab;
    }

    public function setTemplate3Tab(string $tab): void
    {
        $this->template3Tab = $tab;
    }

    /**
     * Get dummy invoice data for preview
     */
    public function getDummyInvoiceData(): array
    {
        return [
            'business' => [
                'name' => 'Sample Business',
                'address' => '123 Business Street, City, Country',
                'phone' => '+1 234 567 890',
                'email' => 'info@samplebusiness.com',
                'logo' => null,
                'monogram' => 'SB',
            ],
            'customer' => [
                'name' => 'John Doe',
                'address' => '456 Customer Road, Town, Country',
                'phone' => '+1 987 654 321',
                'email' => 'john.doe@example.com',
            ],
            'invoice' => [
                'number' => 'INV-001',
                'date' => now()->format('M j, Y'),
                'total' => 1500.00,
                'subtotal' => 1500.00,
                'vat' => 0.00,
                'paid' => 1500.00,
                'balance' => 0.00,
            ],
            'items' => [
                [
                    'name' => 'Product A',
                    'sku' => 'SKU-001',
                    'quantity' => 2,
                    'unit_price' => 500.00,
                    'discount' => 0.00,
                    'total' => 1000.00,
                ],
                [
                    'name' => 'Product B',
                    'sku' => 'SKU-002',
                    'quantity' => 1,
                    'unit_price' => 500.00,
                    'discount' => 0.00,
                    'total' => 500.00,
                ],
            ],
            'payments' => [
                [
                    'method' => 'Cash',
                    'amount' => 1500.00,
                    'reference' => null,
                    'pending' => false,
                ],
            ],
        ];
    }
}
