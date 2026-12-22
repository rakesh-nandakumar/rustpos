<?php

namespace App\Filament\Forms\Components;

use App\Filament\Support\Perm;
use App\Services\BarcodeSlots;
use Filament\Forms\Components\ViewField;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Str;

/**
 * The list in the product form's "Free codes" window: the slots of the series
 * searched for (see BarcodeSlots), each with its free codes. Clicking a code
 * submits the window with it - a deferred `$wire.$set()` of this field rides
 * along with the submit - and the window's action puts it in the Barcode box.
 *
 * Reads its siblings in the window: search, room (free codes only), mine (only
 * the product's supplier) and product_supplier_id.
 */
class BarcodeSlotPicker extends ViewField
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->view('filament.forms.barcode-slot-picker');
        $this->hiddenLabel();
        $this->columnSpanFull();
        $this->viewData(function (Get $get, ViewField $component): array {
            // Supplier names only for whoever may see suppliers, as on the form.
            $showSuppliers = Perm::can('isms_suppliers', 'access');
            $supplierId = $showSuppliers && filled($get('product_supplier_id')) ? (int) $get('product_supplier_id') : null;

            return [
                'lookup' => app(BarcodeSlots::class)->lookup(
                    (string) $get('search'),
                    $get('mine') ? $supplierId : null,
                    (bool) $get('room'),
                    $showSuppliers,
                ),
                'productSupplierId' => $supplierId,
                'showSuppliers' => $showSuppliers,
                'searchStatePath' => Str::beforeLast($component->getStatePath(), '.').'.search',
            ];
        });
    }
}
