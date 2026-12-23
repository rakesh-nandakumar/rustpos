<?php

/**
 * Renders Filament's own markup for the React kit's tests: `php fixtures.php [case]`.
 * Writes <case>.html into resources/js/admin/tests/fixtures (KIT_ROOT picks a work copy). The matching <case>.json is the KIT.md tree.
 * Boots point-filament without a database: forms have no relations and tables use `records()`.
 */

require __DIR__.'/../boot-point-filament.php';

$app = boot_point_filament(__DIR__.'/../../../../point-filament');
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['session.driver' => 'array', 'cache.default' => 'array', 'app.url' => 'http://localhost']);

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Facades\Filament;
use Filament\Forms\Components as F;
use Filament\Infolists\Components as I;
use Filament\Schemas\Components as S;
use Filament\Schemas\Schema;
use Filament\Tables\Columns as C;
use Filament\Tables\Filters as Fl;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;

Filament::setCurrentPanel(Filament::getPanel('central'));

class Fixture extends Livewire\Component implements \Filament\Actions\Contracts\HasActions, \Filament\Schemas\Contracts\HasSchemas, \Filament\Tables\Contracts\HasTable
{
    use \Filament\Actions\Concerns\InteractsWithActions;
    use \Filament\Schemas\Concerns\InteractsWithSchemas;
    use \Filament\Tables\Concerns\InteractsWithTable;

    public static array $case = [];

    public ?array $data = [];

    public function mount(): void
    {
        if (isset(static::$case['schema'])) {
            $this->form->fill(static::$case['data'] ?? []);
        }
        foreach (static::$case['errors'] ?? [] as $key => $message) {
            $this->addError($key, $message);
        }
        foreach (static::$case['selected'] ?? [] as $key) {
            $this->selectedTableRecords[] = $key;
        }
        if ($mount = static::$case['mount'] ?? null) {
            $this->mountAction($mount);
        }
    }

    public function form(Schema $schema): Schema
    {
        $schema->statePath('data')->components(static::$case['schema'] ?? []);
        if (static::$case['operation'] ?? null) {
            $schema->operation(static::$case['operation']);
        }

        return $schema;
    }

    public function demoAction(): Action
    {
        return static::$case['action'];
    }

    public function table(Table $table): Table
    {
        return isset(static::$case['table']) ? (static::$case['table'])($table) : $table;
    }

    public function render(): string
    {
        $body = match (true) {
            isset(static::$case['schema']) => '{{ $this->form }}',
            isset(static::$case['table']) => '{{ $this->table }}',
            isset(static::$case['blade']) => static::$case['blade'],
            default => '',
        };

        return '<div><div id="fx">'.$body.'</div><div id="modals">'.(isset(static::$case['mount']) ? '<x-filament-actions::modals />' : '').'</div></div>';
    }

    public function getRenderHookScopes(): array
    {
        return [static::class];
    }

    public function getBladeData(): array
    {
        return static::$case['with'] ?? [];
    }
}

Livewire\Livewire::component('fixture', Fixture::class);

class FixtureStats extends \Filament\Widgets\StatsOverviewWidget
{
    protected static bool $isLazy = false;

    protected ?string $heading = 'Today';

    protected function getStats(): array
    {
        return [
            \Filament\Widgets\StatsOverviewWidget\Stat::make('Sales', 'Rs 10')->description('Up')->descriptionIcon('heroicon-m-arrow-trending-up')->color('success')->chart([1, 3, 2])->icon('heroicon-o-banknotes'),
            \Filament\Widgets\StatsOverviewWidget\Stat::make('Bills', '4')->url('http://x.test'),
        ];
    }
}

class FixtureChart extends \Filament\Widgets\ChartWidget
{
    protected static bool $isLazy = false;

    protected ?string $heading = 'Sales';

    protected ?string $description = 'By day';

    public ?string $filter = 'week';

    protected function getFilters(): ?array
    {
        return ['week' => 'Week', 'month' => 'Month'];
    }

    protected function getData(): array
    {
        return ['datasets' => [['label' => 'S', 'data' => [1, 2]]], 'labels' => ['a', 'b']];
    }

    protected function getType(): string
    {
        return 'line';
    }
}

function shellPart(string $class): string
{
    $panel = \Filament\Facades\Filament::getCurrentPanel();
    \Filament\Facades\Filament::auth()->setUser((new App\Models\Central\CentralAdmin)->forceFill(['id' => 1, 'name' => 'Ann Lee', 'email' => 'ann@x.test']));
    $item = fn (string $label) => \Filament\Navigation\NavigationItem::make($label)->url('http://x.test/'.strtolower($label));
    $panel->navigation(fn (\Filament\Navigation\NavigationBuilder $builder) => $builder->items([$item('Dashboard')->icon('heroicon-o-home')->isActiveWhen(fn () => true)])->groups([
        \Filament\Navigation\NavigationGroup::make('Master Data')->items([$item('Departments')->icon('heroicon-o-building-office-2')->badge('3', 'danger'), $item('Units')->icon('heroicon-o-scale')]),
        \Filament\Navigation\NavigationGroup::make('Reports')->icon('heroicon-o-chart-bar')->items([$item('Sales')]),
    ]));

    return Livewire\Livewire::mount($class);
}

$cases = require __DIR__.'/cases.php';
$out = (getenv('KIT_ROOT') ?: __DIR__.'/../../..').'/resources/js/admin/tests/fixtures';
@mkdir($out, 0777, true);
file_put_contents("{$out}/palette.json", json_encode(\Filament\Support\Facades\FilamentColor::getColors()));

foreach ($cases as $name => $case) {
    if (isset($argv[1]) && $argv[1] !== $name) {
        continue;
    }
    Fixture::$case = $case();
    try {
        $html = isset(Fixture::$case['html']) ? Fixture::$case['html'] : Livewire\Livewire::mount('fixture');
    } catch (Throwable $e) {
        fwrite(STDERR, "{$name}: ".$e->getMessage().' @ '.$e->getFile().':'.$e->getLine()."\n");

        continue;
    }
    // Livewire's own bookkeeping would change on every run.
    $html = preg_replace('/<!--.*?-->/s', '', $html);
    $html = preg_replace('/ (wire:snapshot|wire:effects|wire:id)="[^"]*"/', '', $html);
    $html = preg_replace('/^[ \t]*\n/m', '', $html);
    file_put_contents("{$out}/{$name}.html", $html);
    echo "{$name} ".strlen($html)."\n";
}
