<?php

use App\Filament\Pages\WriteCheque;
use App\Filament\Resources\ChequeAccountResource\Pages\ManageChequeAccounts;
use App\Filament\Resources\ChequeResource\Pages\ListCheques;
use App\Models\Central\Tenant;
use App\Models\Cheques\Cheque;
use App\Models\Cheques\ChequeAccount;
use App\Models\Permission;
use App\Models\User;
use App\Services\ChequeService;
use App\Services\CurrentContext;
use App\Services\PermissionCatalog;
use App\Support\Cheque\AmountInWords;
use App\Support\Cheque\SriLankanBanks;
use Database\Seeders\LookupSeeder;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionsAndRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * Cheque Writer: a cheque is filled in on Write Cheque, printed onto the
 * bank's own leaf, and kept in Cheque Details.
 */
beforeEach(function (): void {
    (new MenuSeeder)->run();
    (new PermissionsAndRolesSeeder)->run();
    (new LookupSeeder)->run();
    Filament::setCurrentPanel(Filament::getPanel('app'));
});

function chequeAccount(array $overrides = []): ChequeAccount
{
    return ChequeAccount::create($overrides + [
        'bank_key' => 'commercial', 'branch_name' => 'Badulla', 'account_number' => '1520025153',
        'last_cheque_number' => '000123', 'century_printed' => true,
    ]);
}

/** @return array<string, mixed> */
function chequeData(ChequeAccount $account, array $overrides = []): array
{
    return $overrides + [
        'cheque_account_id' => $account->id, 'cheque_date' => '2026-12-14', 'payee' => 'Perera & Sons',
        'amount' => '125,750.50', 'cheque_number' => '000124', 'details' => 'Invoice 88',
        'is_account_payee' => true, 'is_crossed' => true, 'has_company_seal' => false, 'four_digit_year' => false,
    ];
}

function chequeWriterUser(string ...$extra): User
{
    return userWithPermissions('cheque_writer.access', 'cheque_writer.create', ...$extra);
}

it('lists every licensed bank, each with a layout that stays on the leaf', function (): void {
    expect(SriLankanBanks::keys())->toHaveCount(31) // 24 commercial + 6 specialised + "other"
        ->and(array_map('count', array_values(SriLankanBanks::groupedOptions())))->toBe([24, 6, 1]);

    foreach (SriLankanBanks::keys() as $key) {
        $at = SriLankanBanks::layout($key);

        expect($at['date']['x'] + 7.5 * $at['date']['step'])->toBeLessThan(SriLankanBanks::WIDTH, $key)
            ->and($at['payee']['rule'])->toBeLessThan($at['words']['rule'], $key)
            ->and($at['words']['right'])->toBeLessThan($at['amount']['left'], $key)
            // The bottom 16 mm belongs to the bank's magnetic figures.
            ->and($at['words']['rule'] + 2 * $at['words']['step'])->toBeLessThan(SriLankanBanks::HEIGHT - 16, $key);
    }
});

it('writes the amount out in words', function (string $amount, string $words): void {
    expect(AmountInWords::make($amount))->toBe($words);
})->with([
    ['1', 'One Only'],
    ['0.05', 'Cents Five Only'],
    ['100.00', 'One Hundred Only'],
    ['1250.5', 'One Thousand Two Hundred Fifty and Cents Fifty Only'],
    ['125750.50', 'One Hundred Twenty Five Thousand Seven Hundred Fifty and Cents Fifty Only'],
    ['1000000.01', 'One Million and Cents One Only'],
    ['9999999999.99', 'Nine Billion Nine Hundred Ninety Nine Million Nine Hundred Ninety Nine Thousand Nine Hundred Ninety Nine and Cents Ninety Nine Only'],
]);

it('saves a cheque, and numbers the next one after it', function (): void {
    $account = chequeAccount();
    $this->actingAs(chequeWriterUser());

    $answer = Livewire::test(WriteCheque::class)->instance()->writeCheque(chequeData($account));
    $cheque = Cheque::sole();

    expect($answer['ok'])->toBeTrue()
        ->and($answer['account']['last_number'])->toBe('000124')
        ->and($answer['account']['next_number'])->toBe('000125')
        ->and($cheque->amount)->toBe('125750.50')
        ->and($cheque->amount_in_words)->toBe('One Hundred Twenty Five Thousand Seven Hundred Fifty and Cents Fifty Only')
        ->and($cheque->bank_name)->toBe('Commercial Bank of Ceylon PLC')
        ->and($cheque->tenant_id)->toBe(currentTestTenant()->id);
});

it('answers field by field when the cheque is not right, and saves nothing', function (array $wrong, string $field): void {
    $account = chequeAccount();
    $this->actingAs(chequeWriterUser());

    $answer = Livewire::test(WriteCheque::class)->instance()->writeCheque(chequeData($account, $wrong));

    expect($answer['ok'])->toBeFalse()
        ->and($answer['errors'])->toHaveKey($field)
        ->and(Cheque::count())->toBe(0);
})->with([
    [['amount' => '0'], 'amount'],
    [['amount' => '10.555'], 'amount'],
    [['amount' => '-5'], 'amount'],
    [['payee' => '  '], 'payee'],
    [['cheque_number' => '12A'], 'cheque_number'],
    [['cheque_date' => 'soon'], 'cheque_date'],
    [['cheque_account_id' => 999999], 'cheque_account_id'],
]);

it('issues a number once, until the cheque that had it is cancelled', function (): void {
    $account = chequeAccount();
    $this->actingAs(chequeWriterUser('cheque_writer.cancel'));
    $page = Livewire::test(WriteCheque::class)->instance();

    $page->writeCheque(chequeData($account));
    expect($page->writeCheque(chequeData($account))['errors'])->toHaveKey('cheque_number');

    Livewire::test(ListCheques::class)->callTableAction('cancel', Cheque::sole(), ['reason' => 'Wrong name']);
    expect(Cheque::sole()->status)->toBe(Cheque::CANCELLED)
        ->and(Cheque::sole()->cancel_reason)->toBe('Wrong name')
        ->and($page->writeCheque(chequeData($account))['ok'])->toBeTrue();

    // The same number on another account is a different cheque.
    expect($page->writeCheque(chequeData(chequeAccount(['bank_key' => 'boc', 'account_number' => '77'])))['ok'])->toBeTrue();
});

it('prints the cheque once for whoever wrote it, and again only with reprint', function (): void {
    $account = chequeAccount();
    $writer = chequeWriterUser();
    $this->actingAs($writer);
    $cheque = app(ChequeService::class)->write(chequeData($account, ['payee' => '</script><b>Perera</b>']));

    $response = $this->get(tenantUrl("cheques/{$cheque->id}/print"))->assertOk();
    expect($response->getContent())->toContain('125750.50')->not->toContain('</script><b>Perera')
        ->and($cheque->fresh()->print_count)->toBe(1);

    $this->get(tenantUrl("cheques/{$cheque->id}/print"))->assertForbidden();

    $this->actingAs(userWithPermissions('cheque_writer.access', 'cheque_writer.reprint'))
        ->get(tenantUrl("cheques/{$cheque->id}/print"))->assertOk();
    expect($cheque->fresh()->print_count)->toBe(2);

    $cheque->update(['status' => Cheque::CANCELLED]);
    $this->get(tenantUrl("cheques/{$cheque->id}/print"))->assertForbidden();
});

it('keeps one business out of another one\'s cheques', function (): void {
    $account = chequeAccount();
    $this->actingAs(chequeWriterUser('cheque_writer.reprint'));
    $cheque = app(ChequeService::class)->write(chequeData($account));

    $other = Tenant::create(['name' => 'Other', 'slug' => 'other-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);
    app(CurrentContext::class)->runForTenant($other, function () use ($cheque, $account): void {
        expect(Cheque::find($cheque->id))->toBeNull()
            ->and(ChequeAccount::find($account->id))->toBeNull();
    });
});

it('adds an account from the page, taking the year boxes from the bank', function (): void {
    $this->actingAs(chequeWriterUser('cheque_accounts.create'));
    $page = Livewire::test(WriteCheque::class)->instance();

    $saved = $page->addAccount(['bank_key' => 'sampath', 'account_number' => ' 1001 ', 'branch_name' => '', 'last_cheque_number' => '']);
    expect($saved['ok'])->toBeTrue()
        ->and($saved['account']['century_printed'])->toBeTrue()
        ->and($saved['account']['bank_name'])->toBe('Sampath Bank PLC')
        ->and(ChequeAccount::sole()->account_number)->toBe('1001')
        ->and($page->addAccount(['bank_key' => 'hnb', 'account_number' => '1001'])['account']['century_printed'])->toBeFalse()
        ->and($page->addAccount(['bank_key' => 'sampath', 'account_number' => '1001'])['errors'])->toHaveKey('account_number')
        ->and($page->addAccount(['bank_key' => 'other', 'account_number' => '5'])['errors'])->toHaveKey('bank_name')
        ->and($page->addAccount(['bank_key' => 'nonsense', 'account_number' => '5'])['errors'])->toHaveKey('bank_key');
});

it('saves how the printer takes the leaf, and prints a test sheet with it', function (): void {
    $account = chequeAccount();
    $this->actingAs(chequeWriterUser('cheque_accounts.edit'));
    $page = Livewire::test(WriteCheque::class)->instance();
    $nudges = ['date' => ['x' => 1.5, 'y' => '-2'], 'payee' => ['x' => 0, 'y' => 0], 'words' => ['x' => 0, 'y' => 0], 'amount' => ['x' => 0, 'y' => 0]];
    $setup = ['feed' => 'a4_turned_center', 'century_printed' => false, 'offset_x' => '2.5', 'offset_y' => -1, 'nudges' => $nudges];

    $saved = $page->savePrinterSetup($account->id, $setup);
    expect($saved['ok'])->toBeTrue()
        ->and($saved['account'])->toMatchArray(['feed' => 'a4_turned_center', 'offset_x' => 2.5, 'offset_y' => -1.0, 'century_printed' => false])
        ->and($saved['account']['nudges']['date'])->toBe(['x' => 1.5, 'y' => -2.0])
        ->and($page->savePrinterSetup($account->id, ['offset_x' => 80] + $setup)['errors'])->toHaveKey('offset_x');

    $this->get(tenantUrl("cheque-accounts/{$account->id}/test-print"))->assertOk()->assertSee('a4_turned_center', false);
});

it('opens its pages only to those given them', function (): void {
    chequeAccount();
    $this->actingAs(userWithPermissions('dashboard.access'));
    $this->get(tenantUrl('app/write-cheque'))->assertForbidden();
    $this->get(tenantUrl('app/cheques'))->assertForbidden();
    $this->get(tenantUrl('app/cheque-accounts'))->assertForbidden();

    $this->actingAs(userWithPermissions('cheque_writer.access'));
    $this->get(tenantUrl('app/write-cheque'))->assertForbidden();
    Livewire::test(ListCheques::class)->assertOk();

    $this->actingAs(chequeWriterUser('cheque_accounts.access', 'cheque_accounts.create'));
    $this->get(tenantUrl('app/write-cheque'))->assertOk()
        ->assertSee('Hatton National Bank PLC')->assertSee('Account Pay Only')->assertSee('Print Cheque');
    Livewire::test(ManageChequeAccounts::class)->assertOk()->assertSee('1520025153');
});

it('will not delete an account that has cheques', function (): void {
    $account = chequeAccount();
    $this->actingAs(chequeWriterUser('cheque_accounts.access', 'cheque_accounts.delete'));
    app(ChequeService::class)->write(chequeData($account));

    Livewire::test(ManageChequeAccounts::class)->callTableAction('delete', $account);
    expect(ChequeAccount::whereKey($account->id)->exists())->toBeTrue();
});

it('turns the module on for every tenant without closing anything to one that has no ceiling', function (): void {
    $names = collect(PermissionCatalog::allPermissionNames())->filter(fn (string $name): bool => str_starts_with($name, 'cheque_'))->values();
    expect($names)->toHaveCount(9);
    $migration = require database_path('migrations/2026_12_16_000004_register_cheque_writer_permissions.php');

    $limited = currentTestTenant();
    $limited->entitlements()->sync(Permission::whereIn('name', ['pos.access', 'isms_supplier_payments.create'])->pluck('id'));
    $limited->flushEntitlementCache();
    $open = Tenant::create(['name' => 'Open', 'slug' => 'open-'.uniqid(), 'status' => Tenant::STATUS_ACTIVE]);
    $admin = fullAdmin();
    $bookkeeper = userWithPermissions('isms_supplier_payments.create');
    $cashier = userWithPermissions('pos.access');

    $migration->up();
    $migration->up(); // and running it again changes nothing

    expect($limited->entitledPermissionNames())->toContain('pos.access', ...$names->all())
        ->and(DB::table('tenant_permissions')->where('tenant_id', $limited->id)->count())->toBe(11)
        ->and(DB::table('tenant_permissions')->where('tenant_id', $open->id)->count())->toBe(0)
        ->and($open->hasEntitlement('cheque_writer.create'))->toBeTrue()
        ->and($open->hasEntitlement('pos.access'))->toBeTrue()
        ->and($admin->fresh()->hasPermissionTo('cheque_accounts.delete'))->toBeTrue()
        ->and($bookkeeper->fresh()->hasPermissionTo('cheque_writer.create'))->toBeTrue()
        ->and($cashier->fresh()->hasPermissionTo('cheque_writer.create'))->toBeFalse();
});
