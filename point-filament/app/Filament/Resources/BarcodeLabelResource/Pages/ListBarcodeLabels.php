<?php

namespace App\Filament\Resources\BarcodeLabelResource\Pages;

use App\Filament\Resources\BarcodeLabelResource;
use App\Filament\Resources\ProductResource;
use App\Filament\Support\LabelPrintOptions;
use App\Http\Controllers\BarcodeLabelPrintController;
use App\Models\Catalog\MainCategory;
use App\Models\Catalog\SubCategory;
use App\Support\BulkProductBarcodePrint;
use App\Support\ProductPrintLabel;
use App\Support\ProductSearch;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class ListBarcodeLabels extends ListRecords
{
    protected static string $resource = BarcodeLabelResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('New label'),
            static::printProductBarcodesAction(),
        ];
    }

    /** Filters narrow the picker; explicit selections remain across filter changes. */
    public static function productQuery(array $mainCategories = [], array $subCategories = [], array $products = []): Builder
    {
        $query = ProductResource::getEloquentQuery();

        if ($products !== []) {
            return $query->whereKey($products);
        }

        return $query
            ->when($mainCategories !== [], fn (Builder $q): Builder => $q->whereIn('main_category_id', $mainCategories))
            ->when($subCategories !== [], fn (Builder $q): Builder => $q->whereIn('sub_category_id', $subCategories));
    }

    public static function printProductBarcodesAction(): Action
    {
        return Action::make('printProductBarcodes')
            ->label('Print product barcodes')
            ->icon(Heroicon::OutlinedPrinter)
            ->authorize(fn (): bool => BarcodeLabelResource::canPrint() && ProductResource::canViewAny())
            ->modalHeading('Print product barcodes')
            ->modalDescription('Filter the catalog and select products across categories. Leave products empty to print all products matching the category filters.')
            ->modalSubmitActionLabel('Open print preview')
            ->schema([
                Select::make('main_categories')
                    ->label('Main categories')
                    ->multiple()->searchable()->options(fn (): array => MainCategory::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->live()
                    ->afterStateUpdated(fn (Set $set) => $set('sub_categories', [])),
                Select::make('sub_categories')
                    ->label('Subcategories')
                    ->multiple()->searchable()
                    ->options(fn (Get $get): array => SubCategory::query()
                        ->when(filled($get('main_categories')), fn (Builder $q): Builder => $q->whereIn('main_category_id', $get('main_categories')))
                        ->orderBy('name')->pluck('name', 'id')->all())
                    ->live(),
                Select::make('products')
                    ->label('Products')
                    ->multiple()->searchable()
                    ->searchPrompt('Search by product name, SKU or barcode')
                    ->getSearchResultsUsing(fn (string $search, Get $get): array => ProductSearch::optionsFor(
                        static::productQuery($get('main_categories') ?? [], $get('sub_categories') ?? []), $search,
                    ))
                    // Selected products remain visible when the filters change.
                    ->getOptionLabelsUsing(fn (array $values): array => ProductResource::getEloquentQuery()->whereKey($values)->pluck('name', 'id')->all())
                    ->helperText('Search and select products one at a time. Selections stay when you change categories. Leave empty to include all matching products.')
                    ->live(),
                Select::make('quantity_mode')
                    ->label('Labels per product')
                    ->options(['one' => 'One per product', 'fixed' => 'Fixed number per product', 'stock' => 'Based on active stock'])
                    ->default('one')->required()->live(),
                TextInput::make('fixed_copies')
                    ->label('Copies per product')->numeric()->default(1)->minValue(1)
                    ->maxValue(BarcodeLabelPrintController::MAX_COPIES)
                    ->required(fn (Get $get): bool => $get('quantity_mode') === 'fixed')
                    ->visible(fn (Get $get): bool => $get('quantity_mode') === 'fixed')->live(onBlur: true),
                ...array_values(array_filter(LabelPrintOptions::schema(), fn ($field): bool => $field->getName() !== 'copies')),
                Placeholder::make('print_run_summary')
                    ->label('Print run')
                    ->content(function (Get $get): string {
                        $plan = static::productPlan([
                            'main_categories' => $get('main_categories') ?? [],
                            'sub_categories' => $get('sub_categories') ?? [],
                            'products' => $get('products') ?? [],
                            'quantity_mode' => $get('quantity_mode') ?? 'one',
                            'fixed_copies' => $get('fixed_copies') ?? 1,
                        ]);

                        return $plan['error'] ?? number_format($plan['products']).' products · '.number_format($plan['labels']).' barcode labels will print.';
                    }),
            ])
            ->action(function (array $data, ListBarcodeLabels $livewire): void {
                $plan = static::productPlan($data);
                if ($plan['error']) {
                    Notification::make()->title('Cannot print this run')->body($plan['error'])->warning()->send();

                    return;
                }

                LabelPrintOptions::open($livewire, 'products.barcodes.print', $plan['ids'], $data, $plan['counts']);
            });
    }

    public static function productPlan(array $data): array
    {
        $main = array_unique($data['main_categories'] ?? []);
        $sub = array_unique($data['sub_categories'] ?? []);
        $selected = array_unique($data['products'] ?? []);
        $error = ['ids' => [], 'counts' => [], 'products' => 0, 'labels' => 0, 'error' => 'The selection changed or is unavailable. Review the filters and products.'];

        if (MainCategory::query()->whereKey($main)->count() !== count($main)
            || SubCategory::query()->whereKey($sub)
                ->when($main !== [], fn (Builder $q): Builder => $q->whereIn('main_category_id', $main))
                ->count() !== count($sub)) {
            return $error;
        }

        if ($selected !== []) {
            $validProducts = ProductResource::getEloquentQuery()->whereKey($selected)->get();
            if ($validProducts->count() !== count($selected) || $validProducts->contains(fn ($product): bool => ! ProductPrintLabel::isPrintable($product))) {
                return $error;
            }
        }

        return BulkProductBarcodePrint::plan(
            static::productQuery($main, $sub, $selected),
            (string) ($data['quantity_mode'] ?? 'one'),
            (int) ($data['fixed_copies'] ?? 1),
        );
    }
}
