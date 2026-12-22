<?php

namespace App\Filament\Pages;

use App\Filament\Resources\ChequeAccountResource;
use App\Filament\Resources\ChequeResource;
use App\Filament\Support\Perm;
use App\Models\Cheques\Cheque;
use App\Models\Cheques\ChequeAccount;
use App\Models\Purchasing\Supplier;
use App\Services\ChequeService;
use App\Services\CurrentContext;
use App\Support\Cheque\SriLankanBanks;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;

/**
 * Write Cheque: fill in the cheque beside a live picture of the bank's leaf,
 * and print it onto the real one. The form and the picture run in the browser
 * (resources/js/cheque-writer.js); the server is asked only to save.
 */
class WriteCheque extends Page
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedPencilSquare;

    protected static string|\UnitEnum|null $navigationGroup = 'Cheque Writer';

    protected static ?string $navigationLabel = 'Write Cheque';

    protected static ?string $title = 'Write Cheque';

    protected static ?string $slug = 'write-cheque';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.write-cheque';

    protected Width|string|null $maxContentWidth = Width::Full;

    public static function canAccess(): bool
    {
        return Perm::can(Cheque::MODULE, 'access') && Perm::can(Cheque::MODULE, 'create');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return 'Choose the bank and account, fill the cheque in, and print it onto the cheque leaf.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('details')->label('Cheque Details')->icon(Heroicon::OutlinedClipboardDocumentList)->color('gray')
                ->url(fn (): string => ChequeResource::getUrl()),
            Action::make('accounts')->label('Bank Accounts')->icon(Heroicon::OutlinedBuildingLibrary)->color('gray')
                ->visible(fn (): bool => ChequeAccountResource::canViewAny())
                ->url(fn (): string => ChequeAccountResource::getUrl()),
        ];
    }

    protected function getViewData(): array
    {
        return [
            'bankGroups' => SriLankanBanks::groupedOptions(),
            'payees' => $this->payees(),
            'canAddAccount' => Perm::can(ChequeAccount::MODULE, 'create'),
            'canSetUpPrinter' => Perm::can(ChequeAccount::MODULE, 'edit'),
            'config' => [
                'banks' => SriLankanBanks::forBrowser(),
                'accounts' => ChequeAccount::query()->where('is_active', true)->orderBy('id')->get()
                    ->map(fn (ChequeAccount $account): array => $account->forBrowser())->all(),
                'today' => now(app(CurrentContext::class)->timezone())->toDateString(),
                'seal' => ChequeAccount::defaultSeal(),
                'tenant' => app(CurrentContext::class)->tenantId(),
            ],
        ];
    }

    /**
     * Names offered under Pay: whoever has been paid before, then the
     * suppliers for a user who may see them.
     *
     * @return array<int, string>
     */
    private function payees(): array
    {
        $paid = Cheque::query()->selectRaw('payee, MAX(id) as latest')->groupBy('payee')->orderByDesc('latest')->limit(300)->pluck('payee');
        $suppliers = Perm::can('isms_suppliers', 'access') ? Supplier::query()->orderBy('name')->limit(2000)->pluck('name') : collect();

        return $paid->concat($suppliers)->filter()->unique()->values()->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function writeCheque(array $data): array
    {
        abort_unless(static::canAccess(), 403);

        return $this->answer(function () use ($data): array {
            $cheque = app(ChequeService::class)->write($data);

            return [
                'print_url' => route('cheques.print', ['cheque' => $cheque->id]),
                'account' => $cheque->account->forBrowser(),
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function addAccount(array $data): array
    {
        abort_unless(static::canAccess(), 403);

        return $this->answer(fn (): array => [
            'account' => app(ChequeService::class)->saveAccount(new ChequeAccount, $data)->forBrowser(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function savePrinterSetup(int $accountId, array $data): array
    {
        abort_unless(static::canAccess(), 403);

        return $this->answer(function () use ($accountId, $data): array {
            $account = app(ChequeService::class)->savePrinterSetup(ChequeAccount::query()->findOrFail($accountId), $data);

            return ['account' => $account->forBrowser(), 'test_url' => route('cheques.test-print', ['account' => $account->id])];
        });
    }

    /**
     * Runs a save, and hands the page its errors field by field.
     *
     * @param  callable(): array<string, mixed>  $save
     * @return array<string, mixed>
     */
    private function answer(callable $save): array
    {
        $this->skipRender();

        try {
            return ['ok' => true] + $save();
        } catch (ValidationException $exception) {
            return ['ok' => false, 'errors' => array_map(fn (array $messages): string => $messages[0], $exception->errors())];
        }
    }
}
