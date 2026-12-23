<?php

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components as F;
use Filament\Infolists\Components as I;
use Filament\Schemas\Components as S;
use Filament\Tables\Columns as C;
use Filament\Tables\Filters as Fl;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;

$form = fn (array $schema, array $data = [], array $extra = []) => fn () => ['schema' => $schema, 'data' => $data] + $extra;
$options = ['cash' => 'Cash', 'card' => 'Card'];

$table = function (array $extra = [], ?array $rows = null) {
    $rows ??= [
        '1' => ['name' => 'Tea', 'price' => 12.5, 'active' => true, 'status' => 'open', 'on' => true, 'kind' => 'a'],
        '2' => ['name' => 'Coffee', 'price' => 20, 'active' => false, 'status' => 'closed', 'on' => false, 'kind' => 'b'],
    ];

    return fn (Table $t) => tap($t->records(fn (int|string $page = 1, int|string $recordsPerPage = 10) => new LengthAwarePaginator($rows, count($rows), (int) $recordsPerPage, (int) $page))
        ->columns([C\TextColumn::make('name')->sortable()->searchable(), C\TextColumn::make('price')->alignEnd(), C\IconColumn::make('active')->boolean()]), fn ($t) => array_walk($extra, fn ($f) => $f($t)));
};

return [
    'text-input' => $form([F\TextInput::make('name')->required()->helperText('Help text')->maxLength(100)]),
    'text-input-affixes' => $form([F\TextInput::make('price')->numeric()->prefix('Rs')->suffix('.00')->prefixIcon('heroicon-o-banknotes')->suffixAction(Action::make('calc')->icon('heroicon-m-pencil-square'))->hint('Gross')->hintIcon('heroicon-m-question-mark-circle')->hintColor('danger')], [], ['errors' => ['data.price' => 'The price field is required.']]),
    'text-input-disabled' => $form([F\TextInput::make('code')->disabled()->placeholder('Auto')->readOnly()->password()->revealable()]),
    'textarea' => $form([F\Textarea::make('note')->rows(3)->columnSpanFull()->placeholder('Note')->autosize()]),
    'checkbox' => $form([F\Checkbox::make('agree')->label('I agree')->accepted()]),
    'toggle' => $form([F\Toggle::make('active')->label('Active')], ['active' => true]),
    'toggle-off-inline' => $form([F\Toggle::make('active')->inline(false)->onIcon('heroicon-m-check')->offColor('danger')]),
    'radio' => $form([F\Radio::make('pay')->options($options)->descriptions(['cash' => 'Notes'])], ['pay' => 'cash']),
    'radio-inline-boolean' => $form([F\Radio::make('pay')->boolean()->inline()]),
    'checkbox-list' => $form([F\CheckboxList::make('pays')->options($options)->columns(2)->bulkToggleable()->searchable()]),
    'toggle-buttons' => $form([F\ToggleButtons::make('pay')->options($options)->icons(['cash' => 'heroicon-o-banknotes'])->colors(['card' => 'danger'])->inline()], ['pay' => 'cash']),
    'toggle-buttons-grouped' => $form([F\ToggleButtons::make('pay')->options($options)->grouped()]),
    'select-native' => $form([F\Select::make('pay')->options($options)->required()]),
    'select-searchable' => $form([F\Select::make('pay')->options($options)->searchable()->native(false)->multiple()]),
    'select-grouped' => $form([F\Select::make('pay')->options(['Money' => $options])->prefixIcon('heroicon-o-banknotes')]),
    'tags-input' => $form([F\TagsInput::make('tags')->placeholder('New tag')->suggestions(['a'])], ['tags' => ['x']]),
    'color-picker' => $form([F\ColorPicker::make('color')]),
    'date-picker' => $form([F\DatePicker::make('day')], ['day' => '2026-01-02']),
    'date-picker-native-false' => $form([F\DateTimePicker::make('at')->native(false)->seconds(false)]),
    'date-time-picker' => $form([F\DateTimePicker::make('at')->required()]),
    'time-picker' => $form([F\TimePicker::make('at')->seconds(false)]),
    'file-upload' => $form([F\FileUpload::make('logo')->image()->disk('public')->directory('logos')]),
    'one-time-code' => $form([F\OneTimeCodeInput::make('code')]),
    'hidden' => $form([F\Hidden::make('id')]),
    'placeholder' => $form([F\Placeholder::make('total')->content('Rs 10.00')]),
    'view-field' => $form([F\Placeholder::make('total')->content(new Illuminate\Support\HtmlString('<b>bold</b>'))->hiddenLabel()]),
    'repeater' => $form([F\Repeater::make('items')->schema([F\TextInput::make('qty')])->columns(2)->collapsible()->cloneable()->reorderableWithButtons()->itemLabel(fn (array $state) => 'Line')], ['items' => [['qty' => 1], ['qty' => 2]]]),
    'repeater-empty' => $form([F\Repeater::make('items')->schema([F\TextInput::make('qty')])->defaultItems(0)->addActionLabel('Add line')]),
    'repeater-simple' => $form([F\Repeater::make('tags')->simple(F\TextInput::make('tag'))], ['tags' => ['a']]),
    'repeater-table' => $form([F\Repeater::make('items')->table([F\Repeater\TableColumn::make('Item'), F\Repeater\TableColumn::make('Qty')->width('100px')->alignEnd()->markAsRequired()])->schema([F\TextInput::make('item'), F\TextInput::make('qty')])], ['items' => [['item' => 'a', 'qty' => 1]]]),

    'section' => $form([S\Section::make('Details')->description('About it')->icon('heroicon-o-cube')->columns(2)->schema([F\TextInput::make('a'), F\TextInput::make('b')->columnSpan(2)])]),
    'section-collapsed' => $form([S\Section::make('More')->collapsed()->compact()->schema([F\TextInput::make('a')])->headerActions([Action::make('x')->label('Do')])->footerActions([Action::make('y')])]),
    'section-plain' => $form([S\Section::make()->schema([F\TextInput::make('a')])->secondary()]),
    'grid-group' => $form([S\Grid::make(3)->schema([S\Group::make([F\TextInput::make('a')])->columnSpan(2), F\TextInput::make('b')])]),
    'tabs' => $form([S\Tabs::make('Tabs')->tabs([S\Tabs\Tab::make('General')->icon('heroicon-o-cube')->badge('2')->schema([F\TextInput::make('a')]), S\Tabs\Tab::make('Other')->schema([F\TextInput::make('b')])])]),
    'callout' => $form([S\Callout::make('Heads up')->description('Careful')->warning()]),
    'text' => $form([S\Text::make('Plain words')->color('gray'), S\Text::make('Badge')->badge()->color('success')]),
    'actions' => $form([S\Actions::make([Action::make('a')->label('Primary'), Action::make('b')->color('gray')->outlined()])]),

    'entries' => $form([
        I\TextEntry::make('name')->state('Tea'),
        I\TextEntry::make('price')->state('12.5')->badge()->color('success')->icon('heroicon-m-check'),
        I\TextEntry::make('none')->placeholder('-')->helperText('Note'),
        I\TextEntry::make('list')->state(['a', 'b'])->listWithLineBreaks()->bulleted(),
        I\TextEntry::make('tags')->state(['x', 'y'])->badge(),
        I\TextEntry::make('note')->state('Plain')->icon('heroicon-m-check')->iconColor('success')->color('danger')->prefix('Rs ')->suffix(' only'),
        I\IconEntry::make('on')->state(true)->boolean(),
        I\KeyValueEntry::make('pairs')->state(['k' => 'v']),
        I\TextEntry::make('site')->state('Site')->url('http://x.test')->openUrlInNewTab()->copyable()->weight('bold')->size('lg')->color('primary'),
    ], [], ['record' => true]),
    'repeatable-entry' => $form([I\RepeatableEntry::make('lines')->state([['a' => 'x']])->schema([I\TextEntry::make('a')])->columns(2)]),

    'buttons' => fn () => ['blade' => '{{ $this->demoAction }}', 'action' => Action::make('demo')->label('Save')->icon('heroicon-m-check')->badge('3')],
    'link' => fn () => ['blade' => '{{ $this->demoAction }}', 'action' => Action::make('demo')->label('Open')->link()->url('http://x.test', true)->icon('heroicon-m-eye')->color('gray')],
    'icon-button' => fn () => ['blade' => '{{ $this->demoAction }}', 'action' => Action::make('demo')->label('Delete')->iconButton()->icon('heroicon-m-trash')->color('danger')->tooltip('Delete it')],
    'badge-action' => fn () => ['blade' => '{{ $this->demoAction }}', 'action' => Action::make('demo')->label('New')->badge()->color('info')],
    'button-disabled' => fn () => ['blade' => '{{ $this->demoAction }}', 'action' => Action::make('demo')->label('No')->disabled()->size('sm')->color('warning')],
    'action-group' => fn () => ['blade' => '{{ (\Filament\Actions\ActionGroup::make([\Filament\Actions\Action::make("view")->icon("heroicon-m-eye"), \Filament\Actions\Action::make("delete")->color("danger")]))->livewire($this) }}'],
    'modal-confirm' => fn () => ['mount' => 'demo', 'action' => Action::make('demo')->label('Delete')->color('danger')->requiresConfirmation()->modalHeading('Delete thing')->modalDescription('Sure?')->modalIcon('heroicon-o-trash')],
    'modal-form' => fn () => ['mount' => 'demo', 'action' => Action::make('demo')->label('Edit')->schema([F\TextInput::make('name')])->slideOver()->modalWidth('lg')],

    'table' => fn () => ['table' => $table()],
    'table-full' => fn () => ['table' => $table([
        fn (Table $t) => $t->heading('Products')->description('All')->headerActions([Action::make('create')->label('New')])
            ->filters([Fl\TernaryFilter::make('active'), Fl\SelectFilter::make('kind')->options(['a' => 'A'])->default('a')])
            ->recordActions([Action::make('edit')->icon('heroicon-m-pencil-square')->link(), Action::make('delete')->color('danger')->link()])
            ->toolbarActions([BulkActionGroup::make([BulkAction::make('delete')->color('danger')])])
            ->recordUrl(fn () => 'http://x.test/1')
            ->striped(),
        fn (Table $t) => $t->pushColumns([
            C\TextColumn::make('status')->badge()->color(fn ($state) => $state === 'open' ? 'success' : 'gray')->toggleable()->description('d')->copyable(),
            C\ToggleColumn::make('on'),
            C\SelectColumn::make('kind')->options(['a' => 'A', 'b' => 'B']),
        ]),
    ])],
    'table-groups' => fn () => ['table' => $table([
        fn (Table $t) => $t->defaultGroup(Filament\Tables\Grouping\Group::make('status')->scopeQueryUsing(fn () => null)->getKeyFromRecordUsing(fn (array $record) => $record['status'])),
    ])],
    'table-empty' => fn () => ['table' => $table([fn (Table $t) => $t->emptyStateDescription('Nothing')->emptyStateActions([Action::make('create')])], [])],

    'stats' => fn () => ['html' => '<div id="fx">'.Livewire\Livewire::mount(FixtureStats::class).'</div>'],
    'chart' => fn () => ['html' => '<div id="fx">'.Livewire\Livewire::mount(FixtureChart::class).'</div>'],

    'notification' => fn () => ['html' => '<div id="fx">'.Filament\Notifications\Notification::make('n')->title('Saved')->body('All good')->success()->actions([Action::make('see')->link()->url('http://x.test')])->toEmbeddedHtml().'</div>'],
    'sidebar' => fn () => ['html' => '<div id="fx">'.shellPart(Filament\Livewire\Sidebar::class).'</div>'],
    'topbar' => fn () => ['html' => '<div id="fx">'.shellPart(Filament\Livewire\Topbar::class).'</div>'],
    'breadcrumbs' => fn () => ['blade' => '<x-filament::breadcrumbs :breadcrumbs="[\'/a\' => \'Departments\', \'Edit\']" />'],
    'page-header' => fn () => ['blade' => '<x-filament-panels::header heading="Edit Department" subheading="Sub" :breadcrumbs="[\'/a\' => \'Departments\', \'Edit\']" :actions="[\Filament\Actions\Action::make(\'delete\')->color(\'danger\')]" />'],
];
