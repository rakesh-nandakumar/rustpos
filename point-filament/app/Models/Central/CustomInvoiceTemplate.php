<?php

namespace App\Models\Central;

use Illuminate\Database\Eloquent\Model;

class CustomInvoiceTemplate extends Model
{
    protected $fillable = [
        'name',
        'description',
        'sections',
        'item_columns',
        'header_fields',
        'footer_fields',
        'header_background',
        'header_text_color',
        'font_family',
        'font_size',
        'show_divider_lines',
        'divider_style',
        'layout',
        'paper_size',
        'is_default',
        'is_active',
    ];

    protected $casts = [
        'sections' => 'array',
        'item_columns' => 'array',
        'header_fields' => 'array',
        'footer_fields' => 'array',
        'layout' => 'array',
        'is_default' => 'boolean',
        'is_active' => 'boolean',
    ];

    /**
     * Get default sections configuration
     */
    public static function defaultSections(): array
    {
        return [
            ['id' => 'header', 'visible' => true, 'order' => 1],
            ['id' => 'meta', 'visible' => true, 'order' => 2],
            ['id' => 'customer', 'visible' => true, 'order' => 3],
            ['id' => 'items', 'visible' => true, 'order' => 4],
            ['id' => 'totals', 'visible' => true, 'order' => 5],
            ['id' => 'payments', 'visible' => true, 'order' => 6],
            ['id' => 'status', 'visible' => true, 'order' => 7],
            ['id' => 'footer', 'visible' => true, 'order' => 8],
        ];
    }

    /**
     * Get default item columns
     */
    public static function defaultItemColumns(): array
    {
        return [
            'name' => ['visible' => true, 'label' => 'Item'],
            'sku' => ['visible' => false, 'label' => 'SKU'],
            'quantity' => ['visible' => true, 'label' => 'Qty'],
            'unit_price' => ['visible' => true, 'label' => 'Price'],
            'discount' => ['visible' => true, 'label' => 'Disc'],
            'total' => ['visible' => true, 'label' => 'Total'],
        ];
    }

    /**
     * Get default header fields
     */
    public static function defaultHeaderFields(): array
    {
        return [
            'logo' => ['visible' => true],
            'business_name' => ['visible' => true],
            'description' => ['visible' => false],
            'address' => ['visible' => true],
            'phone' => ['visible' => true],
            'email' => ['visible' => true],
            'website' => ['visible' => false],
            'branches' => ['visible' => true],
            'registration' => ['visible' => true],
        ];
    }

    /**
     * Get default footer fields
     */
    public static function defaultFooterFields(): array
    {
        return [
            'note' => ['visible' => true],
            'loyalty' => ['visible' => false],
            'footer_note' => ['visible' => true],
        ];
    }

    /**
     * Get a starter drag-and-drop layout for a thermal80 roll (72mm printable).
     * Each element has: id, type, variable, content, x, y, width, height, style.
     */
    public static function defaultLayout(string $paperSize = 'thermal80'): array
    {
        $width = $paperSize === 'a4' ? 210 : 72;

        return [
            [
                'id' => 'el_title',
                'type' => 'text',
                'variable' => null,
                'content' => 'INVOICE',
                'x' => $width / 2 - 20,
                'y' => 4,
                'width' => 40,
                'height' => 8,
                'style' => [
                    'fontFamily' => 'Courier New',
                    'fontSize' => 14,
                    'fontWeight' => 'bold',
                    'color' => '#000000',
                    'textAlign' => 'center',
                ],
            ],
            [
                'id' => 'el_business_name',
                'type' => 'variable',
                'variable' => 'business_name',
                'content' => null,
                'x' => 2,
                'y' => 14,
                'width' => $width - 4,
                'height' => 6,
                'style' => [
                    'fontFamily' => 'Courier New',
                    'fontSize' => 11,
                    'fontWeight' => 'bold',
                    'color' => '#000000',
                    'textAlign' => 'left',
                ],
            ],
            [
                'id' => 'el_invoice_no',
                'type' => 'variable',
                'variable' => 'invoice_number',
                'content' => null,
                'x' => 2,
                'y' => 22,
                'width' => $width - 4,
                'height' => 5,
                'style' => [
                    'fontFamily' => 'Courier New',
                    'fontSize' => 10,
                    'fontWeight' => 'normal',
                    'color' => '#000000',
                    'textAlign' => 'left',
                ],
            ],
            [
                'id' => 'el_invoice_date',
                'type' => 'variable',
                'variable' => 'invoice_date',
                'content' => null,
                'x' => 2,
                'y' => 28,
                'width' => $width - 4,
                'height' => 5,
                'style' => [
                    'fontFamily' => 'Courier New',
                    'fontSize' => 10,
                    'fontWeight' => 'normal',
                    'color' => '#000000',
                    'textAlign' => 'left',
                ],
            ],
            [
                'id' => 'el_customer',
                'type' => 'variable',
                'variable' => 'customer_name',
                'content' => null,
                'x' => 2,
                'y' => 36,
                'width' => $width - 4,
                'height' => 5,
                'style' => [
                    'fontFamily' => 'Courier New',
                    'fontSize' => 10,
                    'fontWeight' => 'normal',
                    'color' => '#000000',
                    'textAlign' => 'left',
                ],
            ],
            [
                'id' => 'el_items',
                'type' => 'items_table',
                'variable' => null,
                'content' => null,
                'x' => 2,
                'y' => 44,
                'width' => $width - 4,
                'height' => 60,
                'style' => [
                    'fontFamily' => 'Courier New',
                    'fontSize' => 9,
                    'fontWeight' => 'normal',
                    'color' => '#000000',
                    'textAlign' => 'left',
                ],
            ],
            [
                'id' => 'el_total',
                'type' => 'variable',
                'variable' => 'total',
                'content' => null,
                'x' => 2,
                'y' => 108,
                'width' => $width - 4,
                'height' => 6,
                'style' => [
                    'fontFamily' => 'Courier New',
                    'fontSize' => 11,
                    'fontWeight' => 'bold',
                    'color' => '#000000',
                    'textAlign' => 'left',
                ],
            ],
        ];
    }

    /**
     * Get all available drag-and-drop variables with their labels and groups.
     */
    public static function availableVariables(): array
    {
        return [
            [
                'id' => 'business',
                'label' => 'Business',
                'variables' => [
                    ['id' => 'business_name', 'label' => 'Business Name', 'preview' => 'Acme Trading'],
                    ['id' => 'business_description', 'label' => 'Description', 'preview' => 'General merchandise'],
                    ['id' => 'business_address', 'label' => 'Address', 'preview' => '123 Main Street, Colombo'],
                    ['id' => 'business_phone', 'label' => 'Phone', 'preview' => '+94 77 123 4567'],
                    ['id' => 'business_email', 'label' => 'Email', 'preview' => 'info@acme.lk'],
                    ['id' => 'business_website', 'label' => 'Website', 'preview' => 'www.acme.lk'],
                    ['id' => 'business_registration_no', 'label' => 'Registration No', 'preview' => 'PV 12345'],
                    ['id' => 'tax_registration_no', 'label' => 'VAT / Tax Reg. No', 'preview' => '123456789'],
                    ['id' => 'tin', 'label' => 'TIN', 'preview' => 'TIN-98765'],
                    ['id' => 'logo', 'label' => 'Logo (image)', 'preview' => 'Business logo'],
                ],
            ],
            [
                'id' => 'invoice',
                'label' => 'Invoice',
                'variables' => [
                    ['id' => 'invoice_number', 'label' => 'Invoice Number', 'preview' => 'INV-001234'],
                    ['id' => 'invoice_date', 'label' => 'Invoice Date', 'preview' => '19 Nov 2026'],
                    ['id' => 'physical_reference', 'label' => 'Book Reference', 'preview' => 'BK-001'],
                    ['id' => 'invoice_title', 'label' => 'Document Title', 'preview' => 'Invoice / Tax Invoice'],
                    ['id' => 'barcode', 'label' => 'Barcode', 'preview' => 'Barcode image'],
                ],
            ],
            [
                'id' => 'customer',
                'label' => 'Customer',
                'variables' => [
                    ['id' => 'customer_name', 'label' => 'Customer Name', 'preview' => 'John Doe'],
                    ['id' => 'customer_address', 'label' => 'Address', 'preview' => '456 High Street, Kandy'],
                    ['id' => 'customer_phone', 'label' => 'Phone', 'preview' => '+94 71 234 5678'],
                    ['id' => 'customer_email', 'label' => 'Email', 'preview' => 'john@example.com'],
                    ['id' => 'customer_nic', 'label' => 'NIC', 'preview' => '123456789V'],
                    ['id' => 'customer_delivery_address', 'label' => 'Delivery Address', 'preview' => 'Same as above'],
                ],
            ],
            [
                'id' => 'meta',
                'label' => 'Sale Details',
                'variables' => [
                    ['id' => 'branch', 'label' => 'Branch', 'preview' => 'Fort Branch'],
                    ['id' => 'till', 'label' => 'Till', 'preview' => 'Till 1'],
                    ['id' => 'rep', 'label' => 'Sales Rep', 'preview' => 'Agent Smith'],
                    ['id' => 'channel', 'label' => 'Channel', 'preview' => 'POS'],
                ],
            ],
            [
                'id' => 'totals',
                'label' => 'Totals',
                'variables' => [
                    ['id' => 'subtotal', 'label' => 'Subtotal', 'preview' => 'Rs. 1,000.00'],
                    ['id' => 'line_discount', 'label' => 'Line Discount', 'preview' => '-Rs. 50.00'],
                    ['id' => 'invoice_discount', 'label' => 'Invoice Discount', 'preview' => '-Rs. 25.00'],
                    ['id' => 'vat', 'label' => 'VAT', 'preview' => 'Rs. 150.00'],
                    ['id' => 'total', 'label' => 'Total Payable', 'preview' => 'Rs. 1,075.00'],
                    ['id' => 'paid', 'label' => 'Paid Amount', 'preview' => 'Rs. 1,075.00'],
                    ['id' => 'balance', 'label' => 'Balance Due', 'preview' => 'Rs. 0.00'],
                    ['id' => 'tendered', 'label' => 'Tendered', 'preview' => 'Rs. 1,100.00'],
                    ['id' => 'change', 'label' => 'Change', 'preview' => 'Rs. 25.00'],
                ],
            ],
        ];
    }

    /**
     * Get default paper size options.
     */
    public static function paperSizeOptions(): array
    {
        return [
            'thermal80' => '80 mm Thermal Roll',
            'a4' => 'A4 Sheet',
        ];
    }
}
