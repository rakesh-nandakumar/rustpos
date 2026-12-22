<?php

namespace App\Filament\Resources\UnlistedItemCodeResource\Pages;

use App\Filament\Resources\UnlistedItemCodeResource;
use App\Models\Catalog\Product;
use App\Models\Catalog\UnlistedItemCode;
use App\Services\AuditLog;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;

class ListUnlistedItemCodes extends ListRecords
{
    protected static string $resource = UnlistedItemCodeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('salesReport')
                ->label('Sales report')
                ->icon(Heroicon::OutlinedChartBar)
                ->color('gray')
                ->url(fn (): ?string => UnlistedItemCodeResource::salesReportUrl())
                ->visible(fn (): bool => UnlistedItemCodeResource::salesReportUrl() !== null),
            $this->fromProductsAction(),
            CreateAction::make(),
        ];
    }

    /**
     * Turns catalogue products that stand in for "type the price" goods -
     * the Visvam "*1 SALE ITEM", "2 COSMETIC ITEM", "3 STATIONARY ITEM" … -
     * into codes: the product's code, name, categories and unit become the
     * code's, and the product is linked so its past sales count under it.
     * The products themselves are left as they are.
     */
    protected function fromProductsAction(): Action
    {
        return Action::make('fromProducts')
            ->label('Add from products')
            ->icon(Heroicon::OutlinedSquaresPlus)
            ->color('gray')
            ->visible(fn (): bool => UnlistedItemCodeResource::canCreate())
            ->modalHeading('Add codes from products')
            ->modalDescription('Products with a short code (up to three characters, such as *1, 2 or 3) or a code starting with *. Each one you tick becomes an unlisted item code with the product\'s code, name, categories and unit. A selling price of Rs 1 or less is treated as "typed at the till". The product is linked, so its past sales show under the code in the Unlisted Item Sales report.')
            ->modalSubmitActionLabel('Add codes')
            ->schema([
                CheckboxList::make('product_ids')
                    ->label('Products')
                    ->options(fn (): array => UnlistedItemCode::candidateProducts()
                        ->with(['mainCategory:id,name', 'subCategory:id,name'])
                        ->limit(200)
                        ->get()
                        ->mapWithKeys(fn (Product $p): array => [$p->id => $this->candidateLabel($p)])
                        ->all())
                    ->noSearchResultsMessage('No products match.')
                    ->searchable()
                    ->bulkToggleable()
                    ->columns(1)
                    ->required()
                    ->validationMessages(['required' => 'Tick at least one product. If the list is empty, no product has a short code that is not a code already.']),
            ])
            ->action(function (array $data): void {
                $created = [];
                $skipped = [];

                DB::transaction(function () use ($data, &$created, &$skipped): void {
                    foreach (Product::query()->whereIn('id', $data['product_ids'] ?? [])->get() as $product) {
                        $attributes = UnlistedItemCode::attributesFromProduct($product);

                        if ($attributes['code'] === '' || UnlistedItemCode::query()->where('code', $attributes['code'])->exists()) {
                            $skipped[] = $product->sku ?: $product->name;

                            continue;
                        }

                        $code = UnlistedItemCode::create($attributes + ['is_active' => true]);
                        $created[] = $code->code;

                        AuditLog::record('unlisted_item_code.created', $code, [
                            'code' => $code->code,
                            'name' => $code->name,
                            'product_id' => $product->id,
                            'description' => 'Created unlisted item code '.$code->code.' ("'.$code->name.'") from product '.$product->sku.'.',
                        ]);
                    }
                });

                Notification::make()
                    ->title($created === [] ? 'No codes added' : count($created).' code'.(count($created) === 1 ? '' : 's').' added: '.implode(', ', $created))
                    ->body($skipped === [] ? null : 'Already a code, so skipped: '.implode(', ', $skipped).'.')
                    ->{$created === [] ? 'warning' : 'success'}()
                    ->send();
            });
    }

    private function candidateLabel(Product $product): string
    {
        $category = collect([$product->mainCategory?->name, $product->subCategory?->name])->filter()->implode(' › ');
        $price = (float) $product->default_selling_price;

        return $product->sku.' — '.$product->name
            .($category !== '' ? ' · '.$category : '')
            .' · '.($price > 1 ? number_format($price, 2) : 'price at the till');
    }
}
