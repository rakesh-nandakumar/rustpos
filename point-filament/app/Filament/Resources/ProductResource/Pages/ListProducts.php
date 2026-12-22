<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Filament\Resources\ProductResource;
use App\Filament\Support\LabelPrintOptions;
use App\Filament\Support\Perm;
use App\Http\Controllers\BarcodeLabelPrintController;
use App\Models\Catalog\Product;
use App\Services\AuditLog;
use App\Services\ProductTrackingSettings;
use App\Support\BulkProductBarcodePrint;
use App\Support\ProductPrintLabel;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }

    /**
     * Print a product's barcode.
     *
     * This is the Barcode Labels "Print" (Inventory), for a product: the same
     * dialog - label size, copies of each, show the price - and the same label
     * sheet, opened in a new tab. The dialog's fields are LabelPrintOptions',
     * the one definition the Barcode Labels screen uses too, and the sheet is
     * ProductBarcodePrintController's, which runs the very code the label print
     * runs, so the copies, the layout and the UI cannot differ.
     *
     * Mounted from a card's Print button and from the View barcode dialog,
     * either way as `mountAction('printBarcode', { product: <id> })`.
     */
    public function printBarcodeAction(): Action
    {
        return Action::make('printBarcode')
            ->label('Print')
            ->icon(Heroicon::OutlinedPrinter)
            ->authorize(fn (): bool => ProductResource::canViewAny())
            ->schema(LabelPrintOptions::schema())
            ->action(function (array $data, array $arguments): void {
                // Through the list's own query, so a product the list would not
                // show - another workspace's, Packaging & Add-ons, deleted - is
                // not found here either, whatever id was sent.
                $product = ProductResource::getEloquentQuery()->find($arguments['product'] ?? null);

                if (! $product instanceof Product || ! ProductPrintLabel::isPrintable($product)) {
                    Notification::make()
                        ->title('Nothing to print')
                        ->body($product instanceof Product
                            ? 'This product has neither a barcode nor a SKU to print.'
                            : 'That product could not be found.')
                        ->warning()
                        ->send();

                    return;
                }

                LabelPrintOptions::open($this, 'products.barcodes.print', [$product->getKey()], $data);
            });
    }

    /** Print every printable product in the table's current filtered result. */
    public static function printFilteredBarcodesAction(): Action
    {
        return Action::make('printFilteredBarcodes')
            ->label('Print filtered barcodes')
            ->icon(Heroicon::OutlinedPrinter)
            ->authorize(fn (): bool => ProductResource::canViewAny())
            ->modalHeading('Confirm bulk barcode printing')
            ->modalIcon(Heroicon::OutlinedPrinter)
            ->modalIconColor('warning')
            ->modalDescription(fn (ListProducts $livewire): string => $livewire->hasBarcodePrintFilter()
                ? 'This includes matching products on every page of the table. Review the label count before opening the print preview.'
                : 'No filter is applied. This will include every printable product in the catalog. Review the label count carefully before continuing.')
            ->modalSubmitActionLabel('Confirm and open print preview')
            ->schema([
                Select::make('quantity_mode')
                    ->label('Labels per product')
                    ->options([
                        'stock' => 'Based on active stock',
                        'one' => 'One per product',
                        'fixed' => 'Fixed number per product',
                    ])
                    ->default('one')
                    ->required()
                    ->live(),
                TextInput::make('fixed_copies')
                    ->label('Copies per product')
                    ->numeric()
                    ->default(1)
                    ->minValue(1)
                    ->maxValue(BarcodeLabelPrintController::MAX_COPIES)
                    ->required(fn (Get $get): bool => $get('quantity_mode') === 'fixed')
                    ->visible(fn (Get $get): bool => $get('quantity_mode') === 'fixed')
                    ->live(onBlur: true),
                ...array_values(array_filter(
                    LabelPrintOptions::schema(),
                    fn ($field): bool => $field->getName() !== 'copies',
                )),
                Placeholder::make('print_run_summary')
                    ->label('Print run')
                    ->content(function (Get $get, ListProducts $livewire): string {
                        $plan = BulkProductBarcodePrint::plan(
                            $livewire->getFilteredTableQuery(),
                            (string) ($get('quantity_mode') ?? 'one'),
                            (int) ($get('fixed_copies') ?? 1),
                        );

                        if ($plan['error']) {
                            return $plan['error'];
                        }

                        $stockNote = $get('quantity_mode') === 'stock'
                            ? ' Stock quantities are rounded down to whole units; zero-stock products are skipped.'
                            : '';

                        return number_format($plan['products']).' products · '.number_format($plan['labels']).' barcode labels will print.'.$stockNote;
                    }),
            ])
            ->action(function (array $data, ListProducts $livewire): void {
                $plan = BulkProductBarcodePrint::plan(
                    $livewire->getFilteredTableQuery(),
                    (string) ($data['quantity_mode'] ?? 'one'),
                    (int) ($data['fixed_copies'] ?? 1),
                );

                if ($plan['error']) {
                    Notification::make()->title('Cannot print this run')->body($plan['error'])->warning()->send();

                    return;
                }

                LabelPrintOptions::open(
                    $livewire,
                    'products.barcodes.print',
                    $plan['ids'],
                    $data,
                    $plan['counts'],
                );
            });
    }

    public function hasBarcodePrintFilter(): bool
    {
        // Every filter in the panel above the table narrows the run - the
        // barcode and name boxes are filters like the rest.
        foreach (array_keys($this->getTable()->getFilters()) as $name) {
            $state = $this->getTableFilterState($name) ?? [];

            if (collect($state)->contains(fn ($value): bool => filled($value))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Soft-deletes a product from its card's Delete button. A product with
     * sales/purchase history is not blocked — every line item that already
     * points at it (invoices, orders, GRNs, ...) resolves it via
     * ->withTrashed(), so past documents are unaffected. Once deleted the
     * product simply stops appearing in the default (non-trashed) listing
     * and any picker used to build new documents.
     */
    public function deleteProduct(int $productId): void
    {
        abort_unless(Perm::can('isms_products', 'delete'), 403);

        /** @var Product|null $product */
        $product = ProductResource::getEloquentQuery()
            ->whereKey($productId)
            ->first();

        abort_unless($product, 404);

        $product->delete();

        AuditLog::record('product.deleted', $product, [
            'name' => $product->name,
            'code' => $product->sku,
        ]);

        Notification::make()
            ->title('Product deleted')
            ->body('It no longer appears in the catalog or new-sale pickers. Use the "Deleted" filter to recover it.')
            ->success()
            ->send();
    }

    /**
     * Brings a soft-deleted product back into the active catalog, from the
     * Restore button shown on a trashed card.
     */
    public function restoreProduct(int $productId): void
    {
        abort_unless(Perm::can('isms_products', 'delete'), 403);

        /** @var Product|null $product */
        $product = ProductResource::getEloquentQuery()
            ->withTrashed()
            ->whereKey($productId)
            ->first();

        abort_unless($product, 404);

        $product->restore();

        AuditLog::record('product.restored', $product, [
            'name' => $product->name,
            'code' => $product->sku,
        ]);

        Notification::make()
            ->title('Product restored')
            ->success()
            ->send();
    }

    public function toggleProductTracking(
        int $productId,
        string $field
    ): void {
        /*
         * Changing these settings is a product edit, so use the same
         * permission as the normal Product Edit page.
         */
        abort_unless(
            Perm::can('isms_products', 'edit'),
            403
        );

        $allowedFields = [
            'is_batch_tracked',
            'is_serial_tracked',
            'is_expiry_tracked',
        ];

        abort_unless(
            in_array($field, $allowedFields, true),
            422
        );

        /** @var Product|null $product */
        $product = ProductResource::getEloquentQuery()
            ->whereKey($productId)
            ->first();

        abort_unless($product, 404);

        $oldValue = (bool) $product->{$field};
        $newValue = ! $oldValue;

        /*
         * Expiry tracking only makes sense for batch-tracked products.
         *
         * This matches the exact rule already enforced by the Product
         * create/edit forms.
         */
        if ($field === 'is_expiry_tracked' && ! $product->is_batch_tracked) {
            Notification::make()
                ->title('Expiry tracking requires batch tracking')
                ->body('Enable Batch Tracking first.')
                ->warning()
                ->send();

            return;
        }

        // Same for serial numbers: they are a fact about one item inside a
        // lot, so without batch tracking the switch would silently do nothing.
        if ($field === 'is_serial_tracked' && ! $product->is_batch_tracked) {
            Notification::make()
                ->title('Serial tracking requires batch tracking')
                ->body('Enable Batch Tracking first.')
                ->warning()
                ->send();

            return;
        }

        /*
         * Master Control → Inventory decides which tracking types this
         * workspace offers. The product form only lists those; the quick
         * toggles here must not be a way around that.
         */
        $tracking = app(ProductTrackingSettings::class);

        if (! $tracking->allowsToggling(
            (bool) $product->is_batch_tracked,
            (bool) $product->is_serial_tracked,
            (bool) $product->is_expiry_tracked,
            $field,
        )) {
            Notification::make()
                ->title($tracking->isFlexible() ? 'That tracking type is not offered here' : 'Tracking is fixed for this workspace')
                ->body('Which tracking types products can have is set in Master Control → Inventory.')
                ->warning()
                ->send();

            return;
        }

        /*
         * Turning Batch Tracking OFF must also turn Expiry Tracking OFF.
         *
         * This matches ProductResource::form() and EditProduct.
         */
        if ($field === 'is_batch_tracked' && ! $newValue) {
            $product->is_batch_tracked = false;
            $product->is_expiry_tracked = false;

            $product->save();

            AuditLog::record('product.updated', $product, [
                'name' => $product->name,
                'code' => $product->sku,
                'changed' => [
                    'is_batch_tracked',
                    'is_expiry_tracked',
                ],
                'changes' => [
                    'is_batch_tracked' => [
                        'from' => $oldValue,
                        'to' => false,
                    ],
                    'is_expiry_tracked' => [
                        'from' => true,
                        'to' => false,
                    ],
                ],
            ]);

            Notification::make()
                ->title('Batch tracking disabled')
                ->body('Expiry tracking was also disabled.')
                ->success()
                ->send();

            return;
        }

        $product->{$field} = $newValue;
        $product->save();

        AuditLog::record('product.updated', $product, [
            'name' => $product->name,
            'code' => $product->sku,
            'changed' => [$field],
            'changes' => [
                $field => [
                    'from' => $oldValue,
                    'to' => $newValue,
                ],
            ],
        ]);

        $labels = [
            'is_batch_tracked' => 'Batch tracking',
            'is_serial_tracked' => 'Serial tracking',
            'is_expiry_tracked' => 'Expiry tracking',
        ];

        Notification::make()
            ->title(
                ($labels[$field] ?? 'Product setting')
                .($newValue ? ' enabled' : ' disabled')
            )
            ->success()
            ->send();
    }
}
