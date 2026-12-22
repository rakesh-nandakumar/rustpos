<?php

namespace Database\Seeders;

use App\Models\Central\InvoiceTemplate;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class InvoiceTemplateSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        InvoiceTemplate::updateOrCreate(
            ['name' => 'Default Invoice'],
            [
                'description' => 'Standard A4 invoice template with business branding, customer details, itemized products, totals, and payment information.',
                'template_html' => null, // Will use the default A4 template
                'template_css' => null, // Will use the default A4 template styles
                'is_default' => true,
                'is_active' => true,
            ]
        );
    }
}
