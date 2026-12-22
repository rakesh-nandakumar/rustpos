<?php

namespace App\Filament\Support;

use App\Http\Controllers\BarcodeLabelPrintController;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Illuminate\Support\Js;

/**
 * The "Print" dialog every label print shares.
 *
 * Barcode Labels (Inventory) and the Products list both print through the same
 * sheet (resources/views/barcode-labels/print.blade.php), and both ask the same
 * three questions first: which label stock, how many copies of each, and
 * whether the price prints. They are defined once, here, so the two screens
 * cannot drift apart - change a field, a default or a limit and both follow.
 */
final class LabelPrintOptions
{
    /**
     * The paper decisions, asked once per print run rather than stored on the
     * label: the same label is printed on a roll today and on an A4 sheet
     * tomorrow.
     *
     * @return array<int, Component>
     */
    public static function schema(): array
    {
        return [
            Select::make('size')
                ->label('Label size')
                ->options(BarcodeLabelPrintController::sizeOptions())
                ->required(),
            TextInput::make('copies')
                ->label('Copies of each')
                ->numeric()
                ->default(1)
                ->minValue(1)
                ->maxValue(BarcodeLabelPrintController::MAX_COPIES)
                ->required(),
            Toggle::make('show_price')
                ->label('Show price on label')
                ->default(true)
                ->helperText('On: the price prints under the barcode. Off: the label carries no price — a scan is the only way to know it.'),
        ];
    }

    /**
     * Opens the print sheet for `$ids` in a new tab, with the answers the
     * dialog collected.
     *
     * A print sheet is a bare document with its own @page size - it belongs in
     * its own tab, not in place of the listing the operator is working through.
     *
     * @param  string  $routeName  the sheet's route: each screen has its own, since each finds its own records
     * @param  array<int, int>  $ids
     * @param  array<string, mixed>  $data  the dialog's state (size, copies, show_price)
     * @param  array<int, int>|null  $counts  per-product copies for a bulk run, in the same order as $ids
     */
    public static function open($livewire, string $routeName, array $ids, array $data, ?array $counts = null): void
    {
        if ($ids === []) {
            return;
        }

        $parameters = [
            'ids' => implode(',', $ids),
            'size' => $data['size'] ?? BarcodeLabelPrintController::DEFAULT_SIZE,
            'copies' => (int) ($data['copies'] ?? 1),
            'show_price' => (bool) ($data['show_price'] ?? true) ? 1 : 0,
        ];

        if ($counts !== null) {
            $parameters['counts'] = implode(',', $counts);
        }

        $url = route($routeName, $parameters);

        $livewire->js('window.open('.Js::from($url).", '_blank')");
    }
}
