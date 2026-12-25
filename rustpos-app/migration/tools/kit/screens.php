<?php

/**
 * Writes down what every screen of a panel shows, one line per field, column, button and cell, for
 * `cargo test --test panels screens`: the same screens in Rust have to say the same.
 *
 *     php screens.php app [suppliers ..]      only these slugs
 *
 * KIT_ROOT picks a work copy to write into. `tests/panels/screens/seed.sql` adds rows first, in a
 * transaction that's rolled back; the Rust test runs the same file.
 */

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\Column;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

require __DIR__.'/boot.php';

$point = __DIR__.'/../../../../point-filament';
$root = getenv('KIT_ROOT') ?: __DIR__.'/../../..';
$root = str_replace('\\', '/', realpath($root));
boot_kit($point);
config(['app.url' => 'http://localhost', 'app.name' => 'Laravel']);
URL::forceRootUrl('http://localhost');

/** Plain text, however it's given. */
function plain(mixed $value): ?string
{
    if ($value === null || $value === '' || $value === []) {
        return null;
    }
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }
    if ($value instanceof \Filament\Support\Icons\Heroicon) {
        $value = 'heroicon-'.$value->value;
    }
    if ($value instanceof BackedEnum) {
        $value = (string) $value->value;
    }
    if (is_string($value) && str_starts_with($value, 'heroicon-')) {
        return preg_replace('/^heroicon-(?!o-)([cms]-)?/', 'heroicon-solid-', $value);
    }
    if ($value instanceof \Filament\Schemas\JsContent) {
        return 'js: '.(fn () => $this->content)->call($value);
    }
    if (is_array($value)) {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    $html = match (true) {
        $value instanceof \Illuminate\Contracts\View\View => $value->render(),
        $value instanceof Htmlable => $value->toHtml(),
        default => null,
    };
    if ($html === null) {
        return trim(preg_replace('/\s+/u', ' ', (string) $value));
    }

    return strip($html);
}

function strip(string $html): ?string
{
    $html = preg_replace('#<(script|style|svg|template)\b.*?</\1>#si', ' ', $html);
    $html = preg_replace('/<!--.*?-->/s', ' ', $html);
    // A tag's end is where one word ends too, except for the tags that stand inside a text.
    $html = preg_replace('/<[^>]*>/s', ' ', $html);
    $text = trim(preg_replace('/[\s\x{A0}]+/u', ' ', html_entity_decode($html, ENT_QUOTES | ENT_HTML5)));
    $text = str_replace('http://localhost/', '/', $text);

    return $text === '' ? null : $text;
}

function path_of(mixed $url): ?string
{
    if (! is_string($url) || $url === '') {
        return null;
    }

    return str_starts_with($url, 'http://localhost') ? (substr($url, 16) ?: '/') : $url;
}

/** `{"lg": 2}` as Filament keeps a count of columns: one number, `full`, or by breakpoint. */
function columns_of(mixed $columns): mixed
{
    $columns = is_array($columns) ? $columns : ['lg' => $columns];
    $columns = array_filter($columns, fn ($count) => $count !== null);
    if (in_array('full', $columns, true)) {
        return 'full';
    }
    if (($columns['default'] ?? null) === 1) {
        unset($columns['default']);
    }
    if (array_values($columns) === [1]) {
        return null;
    }

    return match (true) {
        $columns === [] => null,
        array_keys($columns) === ['lg'] => $columns['lg'],
        default => $columns,
    };
}

final class Sheet
{
    /** @var list<string> */
    public array $lines = [];

    public int $depth = 0;

    private bool $isInMenu = false;

    /** One line: the kind, the name, and the properties that have a value. */
    public function line(string $kind, mixed $name = null, array $props = []): void
    {
        $line = str_repeat('  ', $this->depth).$kind;
        if ($name !== null) {
            $line .= ' '.$name;
        }
        foreach ($props as $key => $value) {
            if ($value === null || $value === false || $value === '' || $value === []) {
                continue;
            }
            $value = is_string($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
            $line .= " | {$key}: {$value}";
        }
        $this->lines[] = $line;
    }

    public function nest(Closure $body): void
    {
        $this->depth++;
        $body();
        $this->depth--;
    }

    /** A row's action and one in a menu have icons of their own. */
    private function icon(Action $action, string $place): mixed
    {
        return match (true) {
            $this->isInMenu => $action->getIcon(default: $action->getGroupedIcon()),
            $place === 'row action' => $action->getIcon(default: $action->getTableIcon()),
            default => $action->getIcon(),
        };
    }

    public function action(Action|ActionGroup $action, string $place): void
    {
        if (! $action->isVisible()) {
            return;
        }
        if ($action instanceof ActionGroup) {
            $this->line("{$place} group", null, ['label' => plain($action->getLabel()), 'icon' => plain($action->getIcon())]);
            $this->nest(function () use ($action, $place): void {
                $this->isInMenu = true;
                foreach ($action->getActions() as $one) {
                    $this->action($one, $place);
                }
                $this->isInMenu = false;
            });

            return;
        }
        $this->line($place, $action->getName(), [
            'label' => plain($action->getLabel()),
            'icon' => plain($this->icon($action, $place)),
            'color' => is_array($color = $action->getColor()) ? 'custom' : $color,
            'disabled' => $action->isDisabled(),
            'tooltip' => plain($action->getTooltip()),
            'url' => path_of($action->getUrl()),
            'newTab' => $action->getUrl() !== null && $action->shouldOpenUrlInNewTab(),
        ]);
    }

    /** @param array<Action|ActionGroup> $actions */
    public function actions(array $actions, string $place): void
    {
        foreach ($actions as $action) {
            $this->action($action, $place);
        }
    }

    public function schema(?Schema $schema): void
    {
        foreach ($schema?->getComponents() ?? [] as $component) {
            if ($component instanceof Action || $component instanceof ActionGroup) {
                $this->action($component, 'action');
            } else {
                $this->component($component);
            }
        }
    }

    private function component(Component $component): void
    {
        for ($class = $component::class; ! str_starts_with($class, 'Filament\\'); $class = get_parent_class($class));
        $kind = class_basename($class);
        $kind = ['Field' => 'ViewField', 'Entry' => 'ViewEntry', 'Component' => 'View'][$kind] ?? $kind;
        // These only hold others: what counts is what's in them.
        if (in_array($kind, ['Group', 'Form', 'EmbeddedSchema', 'Flex'], true)) {
            $this->line('Group', null, $this->layout($component));
            $this->nest(fn () => $this->children($component));

            return;
        }
        $get = fn (string $method, mixed ...$arguments): mixed => method_exists($component, $method) ? $component->{$method}(...$arguments) : null;
        $props = [
            'label' => $get('isLabelHidden') ? null : plain($get('getLabel')),
            'heading' => plain($get('getHeading')),
            'description' => method_exists($component, 'getHeading') ? plain($get('getDescription')) : null,
            'required' => (bool) $get('isMarkedAsRequired'),
            'disabled' => $component instanceof \Filament\Forms\Components\Field && $component->isDisabled(),
            'readOnly' => (bool) $get('isReadOnly'),
            'placeholder' => $component instanceof \Filament\Forms\Components\Select && $get('getPlaceholder') === 'Select an option' ? null : plain($get('getPlaceholder')),
            'prefix' => plain($get('getPrefixLabel')),
            'suffix' => plain($get('getSuffixLabel')),
            'hint' => plain($get('getHint')),
            'maxLength' => $get('getMaxLength'),
            'icon' => $component instanceof \Filament\Schemas\Components\Component && ! $component instanceof \Filament\Infolists\Components\Entry ? plain($this->quietly(fn () => $get('getIcon'))) : null,
            'collapsed' => (bool) $get('isCollapsed'),
            'live' => $this->live($component),
            'multiple' => (bool) $get('isMultiple'),
            'visibleJs' => $get('getVisibleJs'),
            'hiddenJs' => $get('getHiddenJs'),
        ];
        $helper = $component->getChildSchema('below_content');
        if ($helper) {
            $texts = array_map(fn ($one) => $one instanceof \Filament\Schemas\Components\Text ? plain($one->getContent()) : null, $helper->getComponents());
            $props['helper'] = implode(' ', array_filter($texts)) ?: null;
        }
        if ($component instanceof \Filament\Schemas\Components\Text) {
            $props['content'] = plain($component->getContent());
        }
        if ($component instanceof \Filament\Forms\Components\Placeholder) {
            $props['content'] = plain($component->getContent());
        } elseif ($component instanceof \Filament\Infolists\Components\Entry) {
            $props += $this->cell($component, $kind);
        }
        // An entry with a view of its own shows only that.
        $own = $component instanceof \Filament\Infolists\Components\Entry && $component->hasView();
        if ($own) {
            $props = array_intersect_key($props, ['label' => 1]);
        }
        // A repeater that draws its rows with one of the app's views says what that view says.
        $drawnByTheApp = $component instanceof \Filament\Forms\Components\Repeater && str_starts_with($component->getView(), 'filament.');
        if ($own || $drawnByTheApp || $kind === 'View' || $kind === 'ViewField' || $kind === 'ViewEntry') {
            $blade = app(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::class);
            $blade->startLivewireRendering($component->getLivewire());
            $props['text'] = strip($component->toHtml());
            // Rust's field wrapper is drawn by React, so the view's text there doesn't start with the label.
            if ($drawnByTheApp) {
                $props['text'] = preg_replace('/^'.preg_quote(plain($component->getLabel()), '/').' /u', '', $props['text']);
            }
            $blade->endLivewireRendering();
        }
        if (method_exists($component, 'getOptions') && $component instanceof \Filament\Forms\Components\Field) {
            $props += $this->options($component);
        }
        $name = method_exists($component, 'getName') ? $component->getStatePath() : null;
        $this->line($kind, $name === null ? null : $this->index($name), $props + $this->layout($component));
        $this->nest(function () use ($component): void {
            foreach (['prefix' => 'getPrefixActions', 'suffix' => 'getSuffixActions'] as $place => $method) {
                $this->actions(method_exists($component, $method) ? $component->{$method}() : [], "{$place} action");
            }
            foreach ($component->getChildSchemas() as $key => $schema) {
                if ($schema instanceof Schema && $key !== 'default' && ! $component instanceof \Filament\Forms\Components\Repeater) {
                    $actions = array_filter($schema->getComponents(), fn ($one) => $one instanceof Action || $one instanceof ActionGroup);
                    $this->actions($actions, "{$key} action");
                }
            }
            $this->children($component);
        });
    }

    private function children(Component $component): void
    {
        if ($component instanceof \Filament\Forms\Components\Repeater) {
            if ($component->isAddable()) {
                $this->action($component->getAction($component->getAddActionName()), 'add');
            }
            foreach ($component->getItems() as $item) {
                $this->line('row');
                $this->nest(fn () => $this->schema($item));
            }

            return;
        }
        if ($component instanceof \Filament\Infolists\Components\RepeatableEntry) {
            foreach ($component->getItems() as $item) {
                $this->line('row');
                $this->nest(fn () => $this->schema($item));
            }

            return;
        }
        $this->schema($component->getChildSchema());
    }

    /** Repeater rows have random keys. */
    private function index(string $path): string
    {
        return preg_replace('/\.(record-\d+|[0-9a-f]{8}-[0-9a-f-]{27})(?=\.|$)/', '.*', $path);
    }

    private function quietly(Closure $get): mixed
    {
        try {
            return $get();
        } catch (Throwable) {
            return null;
        }
    }

    private function live(Component $component): mixed
    {
        if (! $component instanceof \Filament\Forms\Components\Field || ! $component->isLive()) {
            return null;
        }

        return match (true) {
            $component->isLiveOnBlur() => 'blur',
            $component->isLiveDebounced() => (int) $component->getLiveDebounce(),
            default => 'change',
        };
    }

    private function layout(Component $component): array
    {
        $has = $component instanceof \Filament\Schemas\Components\Section
            || $component instanceof \Filament\Schemas\Components\Grid
            || $component instanceof \Filament\Schemas\Components\Group
            || $component instanceof \Filament\Schemas\Components\Tabs\Tab
            || $component instanceof \Filament\Forms\Components\Repeater
            || $component instanceof \Filament\Infolists\Components\RepeatableEntry;

        return [
            'columns' => $has ? columns_of($component->getColumns()) : null,
            'span' => columns_of($component->getColumnSpan()),
        ];
    }

    private function options(Component $component): array
    {
        $options = $this->quietly(fn () => $component->getOptions()) ?? [];
        $flat = [];
        foreach ($options as $value => $label) {
            if (is_array($label)) {
                foreach ($label as $inner => $text) {
                    $flat[] = "{$inner}=".plain($text);
                }
            } else {
                $flat[] = "{$value}=".plain($label);
            }
        }

        return [
            'searchable' => method_exists($component, 'isSearchable') && $component->isSearchable(),
            'options' => $flat === [] ? null : count($flat).' '.implode('; ', array_slice($flat, 0, 12)),
        ];
    }

    /** The texts of a table's cell or an entry. */
    private function cell(object $column, string $kind): array
    {
        $state = $column->getState();
        $states = is_array($state) ? array_values($state) : (blank($state) ? [] : [$state]);
        if ($state instanceof Illuminate\Support\Collection) {
            $states = $state->values()->all();
        }
        $props = [];
        if (str_starts_with($kind, 'Text')) {
            $texts = array_map(fn ($one) => plain($column->formatState($one)), $states);
            $props['text'] = implode(', ', array_filter($texts, fn ($text) => filled($text)));
            $props['badge'] = $states !== [] && $column->isBadge();
            if ($states !== []) {
                $color = $column->getColor($states[0]);
                $props['color'] = is_array($color) ? 'custom' : $color;
                $props['icon'] = plain($column->getIcon($states[0]));
            }
        } elseif (str_starts_with($kind, 'Icon')) {
            $states = is_array($state) ? $state : ($state === null ? [] : [$state]);
            $props['icons'] = implode(', ', array_map(fn ($one) => plain($column->getIcon($one)).'/'.(is_array($color = $column->getColor($one)) ? 'custom' : $color), $states)) ?: null;
        } elseif (in_array($kind, ['ToggleColumn', 'SelectColumn'], true)) {
            $props['state'] = plain($state);
        } elseif ($column instanceof Column) {
            $props['text'] = strip($column->toHtml());
        }
        if (($props['text'] ?? $props['icons'] ?? $props['state'] ?? '') === '') {
            $props['placeholder'] = plain($column->getPlaceholder());
        }
        if ($column instanceof \Filament\Tables\Columns\TextColumn) {
            $props['below'] = plain($column->getDescriptionBelow());
            $props['above'] = plain($column->getDescriptionAbove());
        }
        if ($states !== []) {
            $props['tooltip'] = plain($column->getTooltip($states[0]));
        }
        $props['link'] = path_of($column->getUrl());

        return $props;
    }

    public function table(Table $table, object $page): void
    {
        $this->line('table', null, [
            'heading' => plain($table->getHeading()),
            'description' => plain($table->getDescription()),
            'search' => $table->isSearchable() ? plain($table->getSearchPlaceholder()) ?? 'Search' : null,
            'groups' => array_values(array_map(fn ($group) => plain($group->getLabel()), $table->getGroups())),
        ]);
        $this->nest(function () use ($table, $page): void {
            $this->actions($table->getHeaderActions(), 'header action');
            $this->actions(array_filter($table->getToolbarActions(), fn ($one) => ! $one instanceof \Filament\Actions\BulkActionGroup && ! $one->isBulk()), 'header action');
            $this->actions(array_filter($table->getToolbarActions(), fn ($one) => $one instanceof \Filament\Actions\BulkActionGroup || $one->isBulk()), 'bulk action');
            if ($table->getFilters() !== []) {
                $this->line('filters', null, ['columns' => $table->getFiltersFormColumns(), 'layout' => $table->getFiltersLayout()->name]);
                $this->nest(fn () => $this->schema($table->getFiltersForm()));
                foreach ($table->getFilterIndicators() as $indicator) {
                    $this->line('indicator', plain($indicator->getLabel()));
                }
            }
            $columns = $table->getVisibleColumns();
            foreach ($columns as $column) {
                $this->line('column', $column->getName(), [
                    'label' => plain($column->getLabel()),
                    'sortable' => $column->isSortable(),
                    'align' => ($align = plain($column->getAlignment())) === 'start' ? null : $align,
                ]);
            }
            foreach ($table->getColumns() as $column) {
                if ($column->isToggleable() && $column->isVisible()) {
                    $this->line('toggleable', $column->getName(), ['label' => plain($column->getLabel()), 'hidden' => $column->isToggledHidden()]);
                }
            }
            $records = $page->getTableRecords();
            $total = $records instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator ? $records->total() : count($records);
            $this->line('rows', $total);
            if ($total === 0) {
                $this->line('empty', null, [
                    'heading' => plain($table->getEmptyStateHeading()),
                    'description' => plain($table->getEmptyStateDescription()),
                ]);
                $this->actions($table->getEmptyStateActions(), 'empty action');
            }
            $loop = new stdClass;
            $loop->iteration = 0;
            foreach ($records as $record) {
                $loop->iteration++;
                $this->row($table, $page, $record, $columns, $loop);
            }
            if ($total > 0 && $table->hasSummary($page->getAllTableSummaryQuery())) {
                $this->summary($table, $page);
            }
        });
    }

    private function summary(Table $table, object $page): void
    {
        $query = $page->getAllTableSummaryQuery();
        foreach ($table->getVisibleColumns() as $column) {
            foreach ($column->getSummarizers() as $summarizer) {
                $summarizer->query($query);
                $this->line('sum', $column->getName(), ['label' => plain($summarizer->getLabel()), 'text' => plain($summarizer->formatState($summarizer->getState()))]);
            }
        }
    }

    private function row(Table $table, object $page, mixed $record, array $columns, stdClass $loop): void
    {
        $this->line('row', $page->getTableRecordKey($record), ['url' => path_of($table->getRecordUrl($record)), 'action' => $table->getRecordAction($record)]);
        $this->nest(function () use ($table, $record, $columns, $loop): void {
            foreach ($columns as $column) {
                for ($class = $column::class; ! str_starts_with($class, 'Filament\\'); $class = get_parent_class($class));
                $column->clearCachedState();
                $column->record($record);
                $column->rowLoop($loop);
                $this->line('cell', $column->getName(), $this->cell($column, class_basename($class)));
            }
            foreach ($table->getRecordActions() as $action) {
                $action = $action->getClone();
                $action->record($record);
                $this->action($action, 'row action');
            }
        });
    }

    public function data(mixed $data, string $path = 'data'): void
    {
        foreach ($data ?? [] as $key => $value) {
            // Every row that PHP reads has its dates in the shape of its casts; the form shows none of them.
            if (in_array($key, ['created_at', 'updated_at'], true)) {
                continue;
            }
            if (is_string($key) && preg_match('/^(record-\d+|[0-9a-f]{8}-[0-9a-f-]{27})$/', $key)) {
                $key = '*';
            }
            if (is_array($value) && $value !== []) {
                $this->data($value, "{$path}.{$key}");
            } else {
                $value = $value instanceof DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value;
                if (is_string($value) && preg_match('/^(\d{4}-\d\d-\d\d)T(\d\d:\d\d:\d\d)\.\d+Z$/', $value, $date)) {
                    $value = "{$date[1]} {$date[2]}";
                }
                $value = is_float($value) && floor($value) === $value ? (int) $value : $value;
                $this->line("{$path}.{$key}", '=', ['' => null]);
                $this->lines[array_key_last($this->lines)] .= ' '.json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }
    }

    public function widget(string $class, array $properties): void
    {
        $this->line('widget', class_basename($class));
        $this->nest(function () use ($class, $properties): void {
            $widget = Livewire::test($class, $properties)->instance();
            if ($widget instanceof \Filament\Widgets\StatsOverviewWidget) {
                foreach ((new ReflectionMethod($widget, 'getCachedStats'))->invoke($widget) as $stat) {
                    $this->line('stat', plain($stat->getLabel()), [
                        'value' => plain($stat->getValue()),
                        'description' => plain($stat->getDescription()),
                        'color' => is_array($color = $stat->getColor()) ? 'custom' : $color,
                        'icon' => plain($stat->getIcon()),
                        'url' => path_of($stat->getUrl()),
                    ]);
                }
            } elseif ($widget instanceof \Filament\Widgets\ChartWidget) {
                $this->line('chart', null, [
                    'heading' => plain($widget->getHeading()),
                    'type' => (new ReflectionMethod($widget, 'getType'))->invoke($widget),
                    'data' => (new ReflectionMethod($widget, 'getCachedData'))->invoke($widget),
                ]);
            } elseif ($widget instanceof \Filament\Widgets\TableWidget) {
                $this->table($widget->getTable(), $widget);
            } else {
                $this->line('html', null, ['text' => strip(Livewire::test($class, $properties)->html())]);
            }
        });
    }

    public function page(string $class, array $parameters): ?object
    {
        $test = Livewire::test($class, $parameters);
        $page = $test->instance();
        if ($page === null) {
            $this->line('redirect', path_of($test->effects['redirect'] ?? null));

            return null;
        }
        $this->line('title', plain($page->getTitle()));
        $this->line('heading', plain($page->getHeading()));
        $this->line('subheading', plain($page->getSubheading()));
        foreach ($page->getBreadcrumbs() as $url => $label) {
            $this->line('crumb', plain($label), ['url' => is_string($url) ? path_of($url) : null]);
        }
        $this->actions($page->getCachedHeaderActions(), 'page action');
        foreach ([...$page->getVisibleHeaderWidgets(), ...$page->getVisibleFooterWidgets()] as $widget) {
            [$name, $properties] = $widget instanceof \Filament\Widgets\WidgetConfiguration
                ? [$widget->widget, $widget->getProperties()]
                : [$widget, []];
            $this->widget($name, [...$page->getWidgetData(), ...$properties]);
        }
        if (method_exists($page, 'getCachedTabs')) {
            foreach ($page->getCachedTabs() as $key => $tab) {
                $this->line('tab', $key, ['label' => plain($tab->getLabel()), 'badge' => plain($tab->getBadge()), 'color' => is_array($color = $tab->getBadgeColor()) ? 'custom' : $color]);
            }
        }
        if ($page instanceof \Filament\Tables\Contracts\HasTable) {
            $this->table($page->getTable(), $page);
        }
        if ($page instanceof \Filament\Resources\Pages\CreateRecord || $page instanceof \Filament\Resources\Pages\EditRecord) {
            $this->schema($page->form);
            $this->actions((new ReflectionMethod($page, 'getFormActions'))->invoke($page), 'form action');
            $this->data($page->data);
        }
        $draws = (new ReflectionProperty($page, 'view'))->getValue($page);
        if ($draws !== 'filament-panels::pages.page' && ! str_starts_with($draws, 'filament-panels::')) {
            foreach (method_exists($page, 'form') && ! $page instanceof \Filament\Resources\Pages\CreateRecord ? [$page->form] : [] as $form) {
                $this->schema($form);
                $this->data($page->data ?? []);
            }
            $this->line('page html', null, ['text' => strip($test->html())]);
        }
        if ($page instanceof \Filament\Resources\Pages\ViewRecord) {
            $this->schema((new ReflectionMethod($page, 'hasInfolist'))->invoke($page) ? $page->infolist : $page->form);
        }
        if (method_exists($page, 'getRelationManagers') && isset($page->record)) {
            foreach ($page->getRelationManagers() as $manager) {
                $configured = $manager instanceof \Filament\Resources\RelationManagers\RelationManagerConfiguration ? $manager->relationManager : $manager;
                $this->line('relation', $configured::getTitle($page->getRecord(), $class));
                $this->nest(function () use ($configured, $page, $class): void {
                    $inner = Livewire::test($configured, ['ownerRecord' => $page->getRecord(), 'pageClass' => $class])->instance();
                    $this->table($inner->getTable(), $inner);
                });
            }
        }

        return $page;
    }

    /** The modals behind the page's buttons, one after the other. */
    public function modals(string $class, array $parameters, object $page): void
    {
        $flat = fn (array $actions): array => collect($actions)
            ->flatMap(fn ($action) => $action instanceof ActionGroup ? $action->getFlatActions() : [$action])
            ->filter(fn ($action) => $action->isVisible() && ! $action->isDisabled() && $action->getUrl() === null)
            ->all();
        $mounts = [];
        foreach ($flat($page->getCachedHeaderActions()) as $action) {
            $mounts[] = [$action, []];
        }
        if ($page instanceof \Filament\Tables\Contracts\HasTable) {
            $table = $page->getTable();
            foreach ($flat($table->getHeaderActions()) as $action) {
                $mounts[] = [$action, ['table' => true]];
            }
            $record = collect($page->getTableRecords()->all())->first();
            foreach ($record === null ? [] : $table->getRecordActions() as $action) {
                $action = $action->getClone();
                $action->record($record);
                foreach ($flat([$action]) as $one) {
                    $mounts[] = [$one, ['table' => true, 'recordKey' => (string) $page->getTableRecordKey($record)]];
                }
            }
            foreach ($record === null ? [] : $flat($table->getToolbarActions()) as $action) {
                $mounts[] = [$action, ['table' => true] + ($action->isBulk() ? ['bulk' => true] : [])];
            }
        }
        foreach ($mounts as [$action, $context]) {
            if (! $action->shouldOpenModal() || $action instanceof \Filament\Actions\ExportAction || $action instanceof \Filament\Actions\ExportBulkAction) {
                continue;
            }
            $where = json_encode((object) $context);
            $this->line('modal', $action->getName(), ['context' => $where]);
            $this->nest(function () use ($class, $parameters, $action, $context, $page): void {
                $test = Livewire::test($class, $parameters);
                if (isset($context['bulk'])) {
                    $test->set('selectedTableRecords', [(string) $page->getTableRecordKey(collect($page->getTableRecords()->all())->first())]);
                }
                $test->call('mountAction', $action->getName(), [], $context);
                $mounted = $test->instance()->getMountedAction();
                if ($mounted === null) {
                    $this->line('none');

                    return;
                }
                $this->line('heading', plain($mounted->getModalHeading()));
                $this->line('description', plain($mounted->getModalDescription()));
                $this->line('content', plain($mounted->getModalContent()));
                $submit = $mounted->getModalSubmitAction();
                $this->line('submit', $submit ? plain($submit->getLabel()) : null);
                $this->schema((new ReflectionMethod($test->instance(), 'getMountedActionSchema'))->invoke($test->instance()));
                $this->data($test->instance()->mountedActions[0]['data'] ?? []);
            });
        }
    }
}

$panel = $argv[1] ?? 'app';
$only = array_slice($argv, 2);
$target = "{$root}/tests/panels/screens/{$panel}";
@mkdir($target, recursive: true);

$write = function () use ($panel, $only, $target, $root): void {
    if (is_file($seed = "{$root}/tests/panels/screens/seed.sql")) {
        DB::unprepared(file_get_contents($seed));
    }
    Illuminate\Support\Facades\View::share('errors', new Illuminate\Support\ViewErrorBag);
    Filament::setCurrentPanel($current = Filament::getPanel($panel));
    Filament::bootCurrentPanel();
    foreach ($current->getResources() as $resource) {
        $slug = $resource::getSlug();
        // The archived-invoice mode isn't in Rust.
        if ($slug === 't-a-invoices' || ($only !== [] && ! in_array($slug, $only, true))) {
            continue;
        }
        foreach ($resource::getPages() as $name => $registration) {
            $class = $registration->getPage();
            $records = [null];
            if (in_array(\Filament\Resources\Pages\Concerns\InteractsWithRecord::class, class_uses_recursive($class), true) && ! is_a($class, \Filament\Resources\Pages\CreateRecord::class, true)) {
                $ids = $resource::getEloquentQuery()->reorder()->orderBy((new ($resource::getModel()))->getQualifiedKeyName())->pluck((new ($resource::getModel()))->getQualifiedKeyName());
                $records = $ids->isEmpty() ? [] : array_unique([$ids->first(), $ids->last()]);
            }
            foreach ($records as $record) {
                $file = str_replace('/', '-', $record === null ? "{$slug}.{$name}" : "{$slug}.{$name}.{$record}");
                $sheet = new Sheet;
                $parameters = $record === null ? [] : ['record' => $record];
                DB::beginTransaction();
                try {
                    $url = path_of($resource::getUrl($name, $parameters));
                    $sheet->line('url', $url);
                    $page = $sheet->page($class, $parameters);
                    $page && $sheet->modals($class, $parameters, $page);
                } catch (Symfony\Component\HttpKernel\Exception\HttpExceptionInterface|Illuminate\Auth\Access\AuthorizationException $refusal) {
                    $sheet->line('refused', $refusal instanceof Illuminate\Auth\Access\AuthorizationException ? 403 : $refusal->getStatusCode());
                } catch (Throwable $error) {
                    fwrite(STDERR, "{$file}: ".$error->getMessage().' @ '.$error->getFile().':'.$error->getLine()."\n");

                    continue;
                } finally {
                    DB::rollBack();
                }
                file_put_contents("{$target}/{$file}.txt", implode("\n", $sheet->lines)."\n");
                echo "{$file} ".count($sheet->lines)."\n";
            }
        }
    }
};

DB::beginTransaction();
try {
    if ($panel === 'central') {
        Illuminate\Support\Facades\Auth::shouldUse('central');
        Illuminate\Support\Facades\Auth::guard('central')->setUser(App\Models\Central\CentralAdmin::query()->where('email', 'admin@vellix.com')->firstOrFail());
        $write();
    } else {
        as_admin(function () use ($write): void {
            URL::defaults(['workspace' => 'vellix']);
            app(App\Services\CurrentContext::class)->setAllBranches();
            $write();
        });
    }
} finally {
    DB::rollBack();
}
