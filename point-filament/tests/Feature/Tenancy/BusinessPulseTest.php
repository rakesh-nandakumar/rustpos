<?php

use App\Filament\Central\Pages\Dashboard;
use App\Filament\Central\Widgets\CentralTenantsOverview;
use App\Filament\Central\Widgets\ClockWidget;
use App\Filament\Central\Widgets\RecentTenantsWidget;
use App\Filament\Central\Widgets\TenantActivityLogWidget;
use App\Filament\Central\Widgets\TenantFinancialsWidget;
use App\Filament\Central\Widgets\TenantMetricChart;
use App\Filament\Central\Widgets\TenantPeopleWidget;
use App\Filament\Central\Widgets\TenantSignalsWidget;
use App\Filament\Central\Widgets\TenantSummaryWidget;
use App\Filament\Central\Widgets\TenantUsagePieChart;
use App\Filament\Central\Widgets\TenantUsageWidget;
use App\Models\Central\CentralAdmin;
use App\Models\Central\Tenant;
use App\Models\Lookups\Status;
use App\Services\Central\BusinessPulseService;
use App\Services\CurrentContext;
use App\Services\GrossProfitService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\LookupSeeder;
use Filament\Facades\Filament;
use Filament\Widgets\AccountWidget;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\TableWidget;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function (): void {
    $this->seed(LookupSeeder::class);
    Carbon::setTestNow('2026-11-17 12:00:00');
    CarbonImmutable::setTestNow('2026-11-17 12:00:00');
    asCentral();
    Filament::setCurrentPanel(Filament::getPanel('central'));
    $this->admin = CentralAdmin::create(['name' => 'Owner', 'email' => 'owner@example.test', 'password' => 'password', 'is_active' => true]);
    $this->actingAs($this->admin, 'central');
});

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

function pulseTenant(string $name = 'Live business', string $currency = 'LKR', array $extra = []): Tenant
{
    $tenant = Tenant::create(array_merge(['name' => $name, 'slug' => 'pulse-'.Str::lower(Str::random(10)), 'status' => Tenant::STATUS_ACTIVE], $extra));
    $tenant->settingsRow()->updateOrCreate([], ['locale_currency' => $currency]);

    return $tenant;
}

/** Saved historical evidence, independent of the POS write workflow. */
function pulseInvoice(Tenant $tenant, float $sales = 100, ?float $cost = 60, string $at = '2026-11-12 12:00:00', array $extra = []): array
{
    $id = DB::table('invoices')->insertGetId($extra + [
        'tenant_id' => $tenant->id, 'uuid' => (string) Str::ulid(), 'invoice_number' => 'PULSE-'.Str::random(15),
        'channel' => 'sales', 'order_status_id' => Status::idOf(Status::CTX_INVOICE_ORDER, Status::CREATED),
        'payment_status_id' => Status::idOf(Status::CTX_INVOICE_PAYMENT, Status::UNPAID),
        'subtotal' => $sales, 'total' => $sales, 'net_total' => $sales, 'invoice_payable' => $sales, 'balance' => 0,
        'created_at' => $at, 'updated_at' => $at,
    ]);
    $lineId = DB::table('invoice_items')->insertGetId([
        'tenant_id' => $tenant->id, 'invoice_id' => $id, 'product_name' => 'Saved item', 'quantity' => 1,
        'unit_price' => $sales, 'line_total' => $sales, 'gross_total' => $sales,
        'cogs_total' => $cost, 'original_net_sales' => $sales, 'created_at' => $at, 'updated_at' => $at,
    ]);

    return [$id, $lineId];
}

function pulseReturn(Tenant $tenant, array $invoice, float $sales = 20, float $cost = 12, string $at = '2026-11-13 12:00:00', bool $cancelled = false): int
{
    $id = DB::table('returns')->insertGetId([
        'tenant_id' => $tenant->id, 'return_number' => 'PULSE-'.Str::random(15),
        'status_id' => Status::idOf(Status::CTX_RETURN, $cancelled ? Status::RETURN_CANCELLED : Status::RETURN_APPROVED),
        'total' => $sales, 'refund_amount' => $sales, 'refund_method_id' => 1, 'created_at' => $at, 'updated_at' => $at,
    ]);
    DB::table('return_items')->insert([
        'tenant_id' => $tenant->id, 'return_id' => $id, 'invoice_id' => $invoice[0], 'invoice_item_id' => $invoice[1],
        'quantity' => .2, 'unit_price' => $sales, 'line_total' => $sales, 'grand_total' => $sales,
        'net_sales_reversal' => $sales, 'verified_cogs_reversal' => $cost, 'assumed_cogs_reversal' => 0,
        'created_at' => $at, 'updated_at' => $at,
    ]);

    return $id;
}

function pulseEntry(Tenant $tenant, string $table, float $amount, string $classification = 'operating', array $extra = []): void
{
    $expense = $table === 'expenses';
    $category = DB::table($expense ? 'expense_categories' : 'other_income_categories')->insertGetId([
        'tenant_id' => $tenant->id, 'name' => Str::random(10), 'classification' => $classification,
    ]);
    $branch = DB::table('warehouses')->insertGetId(['tenant_id' => $tenant->id, 'name' => 'Financial branch', 'is_active' => true]);
    DB::table($table)->insert($extra + [
        'tenant_id' => $tenant->id, 'branch_id' => $branch, 'category_id' => $category, 'amount' => $amount,
        ($expense ? 'expense_date' : 'income_date') => '2026-11-12', 'payment_status' => $expense ? 'unpaid' : 'pending',
    ]);
}

it('isolates live environments currencies statuses and complete comparison periods', function (): void {
    $live = pulseTenant();
    pulseInvoice($live, 100, 60, extra: ['vat_total' => 10, 'net_total' => 110, 'balance' => 35]);
    pulseInvoice($live, 200, 120, '2026-11-05 12:00:00');
    pulseInvoice($live, 999, 0, '2026-11-17 00:00:00');
    pulseInvoice($live, 999, 0, extra: ['order_status_id' => Status::idOf(Status::CTX_INVOICE_ORDER, Status::CANCELLED)]);
    $void = Status::create(['context' => Status::CTX_INVOICE_ORDER, 'code' => Status::VOID, 'name' => 'Void', 'color' => 'gray', 'sort_order' => 99]);
    pulseInvoice($live, 999, 0, extra: ['order_status_id' => $void->id]);
    pulseInvoice($live, 999, 0, extra: ['deleted_at' => now()]);
    pulseInvoice(pulseTenant('USD business', 'USD'), 999, 0);
    $deleted = pulseTenant('Deleted business');
    pulseInvoice($deleted, 999, 0);
    $deleted->delete();
    pulseInvoice(pulseTenant('Suspended business', extra: ['status' => Tenant::STATUS_SUSPENDED]), 50, 30);

    $report = app(BusinessPulseService::class)->report(7, 'LKR');
    expect($report['totals'])->toMatchArray(['net_sales' => 150.0, 'cogs' => 90.0, 'gross_profit' => 60.0])
        ->and($report['previous']['net_sales'])->toBe(200.0)
        ->and($report['sales_change'])->toBe(-25.0)
        ->and($report['invoice_count'])->toBe(2)
        ->and($report['outstanding'])->toBe(35.0)
        ->and($report['from'])->toBe('10 Nov 2026')->and($report['to'])->toBe('16 Nov 2026')
        ->and(array_sum(array_column($report['trend'], 'sales')))->toBe(150.0)
        ->and(array_sum(array_column($report['trend'], 'profit')))->toBe(60.0)
        ->and(app(BusinessPulseService::class)->currencies())->toBe(['LKR', 'USD']);
});

it('reconciles return-date reversals expenses other income and tax without counting templates', function (): void {
    $tenant = pulseTenant();
    pulseInvoice($tenant);
    $oldInvoice = pulseInvoice($tenant, 100, 60, '2026-10-01 12:00:00');
    pulseReturn($tenant, $oldInvoice);
    pulseReturn($tenant, $oldInvoice, cancelled: true);
    pulseEntry($tenant, 'expenses', 10);
    pulseEntry($tenant, 'expenses', 2, 'income_tax');
    pulseEntry($tenant, 'expenses', 999, extra: ['is_template' => true]);
    pulseEntry($tenant, 'expenses', 999, extra: ['deleted_at' => now()]);
    pulseEntry($tenant, 'other_incomes', 5, 'non_operating');

    $report = app(BusinessPulseService::class)->report(7, 'LKR');
    expect($report['totals'])->toMatchArray(['net_sales' => 80.0, 'cogs' => 48.0, 'gross_profit' => 32.0, 'expenses' => 12.0, 'income' => 5.0, 'net_profit' => 25.0, 'estimated' => false]);
    expect(array_sum(array_column($report['trend'], 'sales')))->toBe(80.0)
        ->and(array_sum(array_column($report['trend'], 'net_profit')))->toBe(25.0)
        ->and(array_sum(array_column($report['trend'], 'returns')))->toBe(20.0);
});

it('preserves provisional costs and excludes invalid classifications', function (): void {
    $tenant = pulseTenant();
    pulseInvoice($tenant, cost: null);
    pulseEntry($tenant, 'expenses', 50, 'unknown');
    $report = app(BusinessPulseService::class)->report(7, 'LKR');
    expect($report['totals'])->toMatchArray(['net_sales' => 100.0, 'cogs' => 100.0, 'net_profit' => 0.0, 'estimated' => true])
        ->and($report['costs_estimated'])->toBeTrue()->and($report['missing_expenses'])->toBe(1);
});

it('ranks actionable sales refund margin and till signals with their evidence', function (): void {
    $tenant = pulseTenant('Declining business');
    pulseInvoice($tenant, 1000, 600, '2026-11-05 12:00:00');
    $invoice = pulseInvoice($tenant, 500, 300);
    for ($i = 0; $i < 3; $i++) {
        pulseReturn($tenant, $invoice, 25, 15);
    }
    $branch = DB::table('warehouses')->insertGetId(['tenant_id' => $tenant->id, 'name' => 'Till branch', 'is_active' => true]);
    $till = DB::table('tills')->insertGetId(['tenant_id' => $tenant->id, 'branch_id' => $branch, 'identifier' => 'PULSE-TILL', 'name' => 'Till']);
    DB::table('pos_sessions')->insert(['tenant_id' => $tenant->id, 'branch_id' => $branch, 'till_id' => $till, 'status_id' => Status::idOf(Status::CTX_POS_SESSION, Status::SESSION_CLOSED), 'opened_at' => '2026-11-12 08:00:00', 'closed_at' => '2026-11-12 18:00:00', 'variance' => -50]);
    $margin = pulseTenant('Margin business');
    pulseInvoice($margin, 100, 40, '2026-11-05 12:00:00');
    pulseInvoice($margin, 200, 180);

    $report = app(BusinessPulseService::class)->report(7, 'LKR');
    $titles = array_column($report['signals'], 'title');
    expect($titles)->toContain('Sales are losing momentum', 'Cash refunds deserve a closer look', 'Cash closed below expectations', 'More sales, less margin')
        ->and($report['signals'][0]['impact'])->toBe(575.0)
        ->and($report['shortage'])->toBe(50.0);
    $row = collect($report['tenants'])->firstWhere('id', $tenant->id);
    expect($row['weeks'])->toBe([1])->and($row['refunded'])->toBe(75.0);
});

it('checks landlord authorization before returning cached data', function (): void {
    $tenant = pulseTenant();
    pulseInvoice($tenant);
    app(BusinessPulseService::class)->report(7, 'LKR');
    Auth::guard('central')->logout();
    expect(fn () => app(BusinessPulseService::class)->report(7, 'LKR'))->toThrow(HttpException::class);
    $this->actingAs($this->admin, 'central');
    app(CurrentContext::class)->setTenant($tenant);
    expect(fn () => app(GrossProfitService::class)->centralReport([], [$tenant->id]))->toThrow(HttpException::class);
    asCentral();
    $this->admin->update(['is_active' => false]);
    expect(fn () => app(BusinessPulseService::class)->report(7, 'LKR'))->toThrow(HttpException::class);
});

it('refreshes cached evidence', function (): void {
    $tenant = pulseTenant();
    pulseInvoice($tenant);
    expect(app(BusinessPulseService::class)->report(7, 'LKR')['totals']['net_sales'])->toBe(100.0);
    pulseInvoice($tenant, 50, 30);
    expect(app(BusinessPulseService::class)->report(7, 'LKR')['totals']['net_sales'])->toBe(100.0)
        ->and(app(BusinessPulseService::class)->report(7, 'LKR', refresh: true)['totals']['net_sales'])->toBe(150.0);
});

it('renders real evidence filters and sensitive activity on the landlord dashboard', function (): void {
    $tenant = pulseTenant('Evidence business');
    pulseInvoice($tenant);
    DB::table('audit_logs')->insert(['tenant_id' => $tenant->id, 'action' => 'user.impersonated', 'context' => json_encode(['secret' => 'private-audit-context']), 'created_at' => '2026-11-12 14:00:00']);
    pulseTenant('Dollar business', 'USD');
    $this->get('/'.config('tenancy.central_prefix'))->assertOk()->assertSee('Tenant insights');
    Livewire::test(Dashboard::class)->assertSee('Tenant insights')->set('filters.days', 7)->call('refreshData')->assertOk()
        ->set('filters.currency', 'USD')->assertOk();
});

it('handles an empty portfolio without invented metrics and rejects invalid periods', function (): void {
    Tenant::query()->delete();
    Livewire::test(Dashboard::class)->assertSee('Tenant insights')->assertOk();
    expect(fn () => app(BusinessPulseService::class)->report(36500, 'LKR'))->toThrow(HttpException::class);
});

function pulsePerson(Tenant $tenant, string $name): int
{
    return DB::table('users')->insertGetId(['tenant_id' => $tenant->id, 'name' => $name, 'email' => Str::random(12).'@example.test', 'password' => 'not-used-for-authentication', 'status' => 'active']);
}

function pulseEvent(Tenant $tenant, ?int $person, string $action, string $at = '2026-11-12 14:00:00'): void
{
    DB::table('audit_logs')->insert(['tenant_id' => $tenant->id, 'actor_id' => $person, 'action' => $action, 'description' => 'Recorded test action', 'context' => '{"private":"hidden-context-value"}', 'created_at' => $at]);
}

it('preserves every original central dashboard component and appends native insights', function (): void {
    $tenant = pulseTenant();
    pulseInvoice($tenant);
    $page = Livewire::withoutLazyLoading()->test(Dashboard::class)
        ->assertSee('Total tenants')->assertSee('Recent tenants')->assertSee('Tenant insights')
        ->assertSee('Sales, profit &amp; returns by tenant', escape: false)->assertSee('Who did what?');
    $widgets = array_values($page->instance()->getWidgets());
    foreach ([ClockWidget::class, AccountWidget::class, CentralTenantsOverview::class, RecentTenantsWidget::class] as $legacy) {
        expect($widgets)->toContain($legacy);
    }
    expect(array_search(RecentTenantsWidget::class, $widgets))->toBeLessThan(array_search(TenantFinancialsWidget::class, $widgets))
        ->and(is_subclass_of(TenantMetricChart::class, ChartWidget::class))->toBeTrue()
        ->and(is_subclass_of(TenantFinancialsWidget::class, TableWidget::class))->toBeTrue()
        ->and($page->html())->not->toContain('bp-heatmap', 'bp-scatter', 'Your portfolio, in focus.');
});

it('attributes usage sales and returns to named people within the selected tenant', function (): void {
    $tenant = pulseTenant('Alpha');
    $alice = pulsePerson($tenant, 'Alice');
    $bob = pulsePerson($tenant, 'Bob');
    $invoice = pulseInvoice($tenant, extra: ['created_by' => $alice]);
    pulseInvoice($tenant, 50, 30, extra: ['created_by' => $bob]);
    $returnId = pulseReturn($tenant, $invoice);
    DB::table('returns')->where('id', $returnId)->update(['created_by' => $alice]);
    pulseEvent($tenant, $alice, 'user.login');
    pulseEvent($tenant, $alice, 'user.login');
    pulseEvent($tenant, $alice, 'stock.movement');
    pulseEvent($tenant, null, 'invoice.created');
    $other = pulseTenant('Beta');
    pulseEvent($other, pulsePerson($other, 'Outsider'), 'user.login');

    $filters = ['days' => 7, 'currency' => 'LKR', 'tenant_id' => $tenant->id];
    $report = app(BusinessPulseService::class)->dashboardReport($filters);
    expect(array_column($report['tenants'], 'name'))->toBe(['Alpha'])
        ->and($report['tenants'][0])->toMatchArray(['users' => 2, 'active_users' => 2, 'logins' => 2, 'events' => 4, 'invoices' => 2, 'returns' => 1, 'returned_sales' => 20.0])
        ->and(collect($report['people'])->firstWhere('id', $alice))->toMatchArray(['name' => 'Alice', 'tenant' => 'Alpha', 'events' => 3, 'logins' => 2, 'invoices' => 1, 'returns' => 1, 'refunded' => 20.0]);
    Livewire::test(TenantPeopleWidget::class, ['pageFilters' => $filters])->assertSee('Alice')->assertSee('Bob')->assertDontSee('Outsider')->assertDontSee('hidden-context-value');
    Livewire::test(TenantUsageWidget::class, ['pageFilters' => $filters])->assertSee('Alpha')->assertDontSee('Beta');
    Livewire::test(TenantSummaryWidget::class, ['pageFilters' => $filters])->assertSee('Alpha')->assertDontSee('Beta');
    $pie = Livewire::test(TenantUsagePieChart::class, ['pageFilters' => $filters]);
    $data = (new ReflectionMethod($pie->instance(), 'getData'))->invoke($pie->instance());
    expect($data['labels'])->toBe(['Alice', 'System / unattributed'])->and($data['datasets'][0]['data'])->toBe([3, 1]);
});

it('shows named tenants on simple financial bars and filters every new report', function (): void {
    $alpha = pulseTenant('Alpha');
    $beta = pulseTenant('Beta');
    pulseInvoice($alpha, 100, 60);
    pulseInvoice($beta, 200, 250);
    pulseReturn($alpha, pulseInvoice($alpha, 100, 60, '2026-10-01 12:00:00'));
    $filters = ['days' => 7, 'currency' => 'LKR'];
    foreach (['sales' => [200.0, 80.0], 'profit' => [-50.0, 32.0], 'returns' => [20.0]] as $metric => $expected) {
        $chart = Livewire::test(TenantMetricChart::class, ['pageFilters' => $filters, 'metric' => $metric]);
        $data = (new ReflectionMethod($chart->instance(), 'getData'))->invoke($chart->instance());
        expect($data['datasets'][0]['data'])->toBe($expected)->and($data['labels'])->toContain('Alpha');
        if ($metric !== 'returns') {
            expect($data['labels'])->toContain('Beta');
        }
    }
    $filters['tenant_id'] = $alpha->id;
    Livewire::test(TenantFinancialsWidget::class, ['pageFilters' => $filters])->assertSee('Alpha')->assertDontSee('Beta');
    Livewire::test(TenantSignalsWidget::class, ['pageFilters' => $filters])->assertDontSee('Beta');
    $chart = Livewire::test(TenantMetricChart::class, ['pageFilters' => $filters, 'metric' => 'profit'])->assertSee('Daily profit or loss');
    $data = (new ReflectionMethod($chart->instance(), 'getData'))->invoke($chart->instance());
    expect(array_sum($data['datasets'][0]['data']))->toBe(32.0);
    $page = Livewire::withoutLazyLoading()->test(Dashboard::class)->set('filters.tenant_id', $alpha->id)->assertSee('Alpha')->assertSee('Tenant insights');
    expect($page->instance()->getWidgets())->toContain(TenantSummaryWidget::class);
});

it('shows current activity with its tenant and actor and supports activity filters', function (): void {
    $alpha = pulseTenant('Alpha');
    $beta = pulseTenant('Beta');
    $alice = pulsePerson($alpha, 'Alice');
    pulseEvent($alpha, $alice, 'user.login', '2026-11-17 10:00:00');
    pulseEvent($alpha, $alice, 'invoice.payment_voided');
    pulseEvent($beta, pulsePerson($beta, 'Outsider'), 'user.login');
    Livewire::test(TenantActivityLogWidget::class, ['pageFilters' => ['days' => 7, 'currency' => 'LKR', 'tenant_id' => $alpha->id]])
        ->assertSee('Alpha')->assertSee('Alice')->assertSee('User Login')->assertSee('Invoice Payment Voided')
        ->assertDontSee('Beta')->assertDontSee('Outsider')->assertDontSee('hidden-context-value')
        ->filterTable('action', 'user.login')->assertSee('User Login')->assertCountTableRecords(1);
});

it('rejects forged tenant filters even when cached financial reports exist', function (): void {
    $usd = pulseTenant('Dollar', 'USD');
    foreach ([$usd] as $tenant) {
        expect(fn () => app(BusinessPulseService::class)->dashboardReport(['days' => 7, 'currency' => 'LKR', 'tenant_id' => $tenant->id]))->toThrow(HttpException::class);
    }
    $tenant = pulseTenant();
    pulseInvoice($tenant);
    app(BusinessPulseService::class)->dashboardReport(['days' => 7, 'currency' => 'LKR', 'tenant_id' => $tenant->id]);
    Auth::guard('central')->logout();
    Livewire::test(TenantFinancialsWidget::class, ['pageFilters' => ['days' => 7, 'currency' => 'LKR', 'tenant_id' => $tenant->id]])->assertForbidden();
});

it('keeps credit note refunds separate from cash paid out by people', function (): void {
    $tenant = pulseTenant();
    $person = pulsePerson($tenant, 'Cashier');
    $invoice = pulseInvoice($tenant, 1000, 600, extra: ['created_by' => $person]);
    $cash = pulseReturn($tenant, $invoice, 20, 12);
    $credit = pulseReturn($tenant, $invoice, 40, 24);
    DB::table('returns')->where('id', $cash)->update(['created_by' => $person]);
    DB::table('returns')->where('id', $credit)->update(['created_by' => $person, 'refund_method_id' => 2]);
    $report = app(BusinessPulseService::class)->dashboardReport(['days' => 7, 'currency' => 'LKR', 'tenant_id' => $tenant->id]);
    expect($report['tenants'][0])->toMatchArray(['returns' => 2, 'returned_sales' => 60.0, 'refund_total' => 60.0, 'refunded' => 20.0])
        ->and($report['people'][0])->toMatchArray(['returns' => 2, 'refunded' => 20.0]);
});

it('opens the native evidence dialog for a tenant exception', function (): void {
    $tenant = pulseTenant('Loss business');
    pulseInvoice($tenant, 100, 150);
    $widget = Livewire::test(TenantSignalsWidget::class, ['pageFilters' => ['days' => 7, 'currency' => 'LKR', 'tenant_id' => $tenant->id]])
        ->mountTableAction('evidence', $tenant->id.'-'.sha1('Recorded costs exceed income'));
    expect($widget->instance()->mountedActionShouldOpenModal())->toBeTrue()
        ->and($widget->instance()->getSchema($widget->instance()->getMountedActionSchemaName())->toHtml())->toContain('Loss business', 'The business recorded a loss for this period.');
});
