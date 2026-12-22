<?php

namespace App\Filament\Central\Resources\CustomInvoiceTemplateResource\Pages;

use App\Filament\Central\Resources\CustomInvoiceTemplateResource;
use App\Models\Central\CustomInvoiceTemplate;
use Filament\Forms;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class CreateCustomInvoiceTemplate extends CreateRecord
{
    protected static string $resource = CustomInvoiceTemplateResource::class;

    public function form(Schema $form): Schema
    {
        return $form
            ->schema([
                Section::make('Template Information')
                    ->schema([
                        TextInput::make('name')
                            ->label('Template Name')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('description')
                            ->label('Description')
                            ->nullable(),
                        Toggle::make('is_default')
                            ->label('Set as Tenant Default')
                            ->default(false),
                        Toggle::make('is_active')
                            ->label('Active')
                            ->default(true),
                    ])
                    ->columns(2),

                Section::make('Section Order & Visibility')
                    ->description('Drag to reorder sections, toggle visibility')
                    ->schema([
                        Repeater::make('sections')
                            ->label('Sections')
                            ->schema([
                                Select::make('id')
                                    ->label('Section')
                                    ->options([
                                        'header' => 'Header (Logo, Business Info)',
                                        'meta' => 'Meta (Invoice #, Date, Branch)',
                                        'customer' => 'Customer Details',
                                        'items' => 'Items Table',
                                        'totals' => 'Totals Breakdown',
                                        'payments' => 'Payments',
                                        'status' => 'Status Stamp',
                                        'footer' => 'Footer (Registration, Note)',
                                    ])
                                    ->required(),
                                Toggle::make('visible')
                                    ->label('Visible')
                                    ->default(true),
                                TextInput::make('order')
                                    ->label('Order')
                                    ->numeric()
                                    ->default(1),
                            ])
                            ->default(CustomInvoiceTemplate::defaultSections())
                            ->reorderableWithButtons()
                            ->collapsible()
                            ->itemLabel(fn (array $state): ?string => $state['id'] ?? null),
                    ]),

                Section::make('Item Columns')
                    ->description('Choose which columns to show in the items table')
                    ->schema([
                        CheckboxList::make('item_columns')
                            ->label('Visible Columns')
                            ->options([
                                'name' => 'Item Name',
                                'sku' => 'SKU',
                                'quantity' => 'Quantity',
                                'unit_price' => 'Unit Price',
                                'discount' => 'Discount',
                                'total' => 'Total',
                            ])
                            ->default(['name', 'quantity', 'unit_price', 'discount', 'total']),
                    ]),

                Section::make('Header Fields')
                    ->description('Choose which fields to show in the header')
                    ->schema([
                        CheckboxList::make('header_fields')
                            ->label('Visible Fields')
                            ->options([
                                'logo' => 'Logo',
                                'business_name' => 'Business Name',
                                'description' => 'Description',
                                'address' => 'Address',
                                'phone' => 'Phone',
                                'email' => 'Email',
                                'website' => 'Website',
                                'branches' => 'Branches',
                                'registration' => 'Registration Numbers',
                            ])
                            ->default(['logo', 'business_name', 'address', 'phone', 'email', 'branches', 'registration']),
                    ]),

                Section::make('Footer Fields')
                    ->description('Choose which fields to show in the footer')
                    ->schema([
                        CheckboxList::make('footer_fields')
                            ->label('Visible Fields')
                            ->options([
                                'note' => 'Invoice Note',
                                'loyalty' => 'Loyalty Info',
                                'footer_note' => 'Footer Note',
                            ])
                            ->default(['note', 'footer_note']),
                    ]),

                Section::make('Styling')
                    ->description('Customize the thermal print appearance')
                    ->schema([
                        Grid::make(2)
                            ->schema([
                                ColorPicker::make('header_background')
                                    ->label('Header Background')
                                    ->default('#111'),
                                ColorPicker::make('header_text_color')
                                    ->label('Header Text Color')
                                    ->default('#fff'),
                            ]),
                        Grid::make(2)
                            ->schema([
                                Select::make('font_family')
                                    ->label('Font Family')
                                    ->options([
                                        'Courier New' => 'Courier New (Monospace)',
                                        'Arial' => 'Arial (Sans-serif)',
                                        'Times New Roman' => 'Times New Roman (Serif)',
                                    ])
                                    ->default('Courier New'),
                                TextInput::make('font_size')
                                    ->label('Font Size (px)')
                                    ->numeric()
                                    ->default(11),
                            ]),
                        Grid::make(2)
                            ->schema([
                                Toggle::make('show_divider_lines')
                                    ->label('Show Divider Lines')
                                    ->default(true),
                                Select::make('divider_style')
                                    ->label('Divider Style')
                                    ->options([
                                        '=' => 'Double (=)',
                                        '-' => 'Single (-)',
                                    ])
                                    ->default('='),
                            ]),
                    ]),
            ]);
    }
}
