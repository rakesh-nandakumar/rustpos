/**
 * The nodes that the gallery draws and the DOM test compares: each is what Rust would send for the
 * case of the same name in `migration/tools/kit/cases.php`, whose Filament HTML is in `fixtures/`.
 */
import type {
    Action,
    ComponentNode,
    ComponentProps,
    Errors,
    Kind,
    Modal,
    Notification,
    PageView,
    Shell,
    State,
    TableColumn,
    TableNode,
    TableRow,
    WidgetView,
} from '../types';

export type Case = { name: string; state?: State; errors?: Errors } & (
    | { schema: ComponentNode[] }
    | { table: TableNode }
    | { actions: Action[] }
    | { modals: Modal[] }
    | { widget: WidgetView }
    | { notification: Notification }
    | { shell: 'sidebar' | 'topbar'; panel: Shell }
    | { breadcrumbs: NonNullable<PageView['breadcrumbs']> }
    | { header: Pick<PageView, 'heading' | 'subheading' | 'breadcrumbs' | 'headerActions'> }
);

const node = (
    type: Kind,
    name: string,
    props: ComponentProps = {},
    more: Partial<ComponentNode> = {},
): ComponentNode => ({
    type,
    key: `form.${name}`,
    path: `data.${name}`,
    label: name.charAt(0).toUpperCase() + name.slice(1),
    props,
    ...more,
});
const field = node;
const input = (name: string, props: ComponentProps = {}, more: Partial<ComponentNode> = {}) =>
    field('TextInput', name, props, more);

const action = (name: string, more: Partial<Action> = {}): Action => ({
    type: 'action',
    name,
    label: name.charAt(0).toUpperCase() + name.slice(1),
    view: 'button',
    color: 'primary',
    mount: { name },
    ...more,
});

const items = (...names: string[]): Record<string, Action> =>
    Object.fromEntries(names.map((name) => [name, action(name)]));

const options: [string, string][] = [
    ['cash', 'Cash'],
    ['card', 'Card'],
];

const form = (name: string, schema: ComponentNode[], data: State = {}, errors?: Errors): Case => ({
    name,
    schema,
    state: { data },
    errors,
});

const columns: TableColumn[] = [
    { name: 'name', label: 'Name', sortable: true, searchable: true },
    { name: 'price', label: 'Price', alignment: 'end' },
    { name: 'active', label: 'Active' },
];

const row = (key: string, name: string, price: string, active: boolean): TableRow => ({
    key,
    cells: [
        { type: 'TextColumn', items: [{ text: name }] },
        { type: 'TextColumn', items: [{ text: price }], alignment: 'end' },
        {
            type: 'IconColumn',
            items: [
                active
                    ? { icon: 'heroicon-o-check-circle', color: 'success' }
                    : { icon: 'heroicon-o-x-circle', color: 'danger' },
            ],
        },
    ],
});

const filter = (name: string, label: string, choices: [string, string][], placeholder: string): ComponentNode => ({
    type: 'Group',
    key: `filters.${name}`,
    props: { columnSpan: 1 },
    children: [
        {
            type: 'Select',
            key: `filters.${name}.value`,
            path: `tableFilters.${name}.value`,
            label,
            props: { native: true, placeholder },
            options: choices,
        },
    ],
});

const fullRow = (key: string, name: string, price: string, active: boolean, status: string, kind: string): TableRow => {
    const plain = row(key, name, price, active);
    return {
        ...plain,
        url: 'http://x.test/1',
        cells: [
            ...plain.cells,
            {
                type: 'TextColumn',
                badge: true,
                description: 'd',
                items: [{ text: status, color: status === 'open' ? 'success' : 'gray', copy: status }],
            },
            { type: 'ToggleColumn', state: active },
            {
                type: 'SelectColumn',
                state: kind,
                options: [
                    ['a', 'A'],
                    ['b', 'B'],
                ],
            },
        ],
        actions: [
            action('edit', { view: 'link', icon: 'heroicon-m-pencil-square' }),
            action('delete', { view: 'link', color: 'danger' }),
        ],
    };
};

const table: TableNode = {
    columns,
    rows: [row('1', 'Tea', '12.5', true), row('2', 'Coffee', '20', false)],
    search: { placeholder: 'Search' },
    pagination: { page: 1, perPage: 10, total: 2, lastPage: 1, options: [5, 10, 25, 50], extremeLinks: false },
};

const shell: Shell = {
    id: 'central',
    url: 'http://localhost/admin',
    brand: { name: 'Laravel', logo: 'http://localhost/images/vellix-point-logo.png', logoHeight: '1.5rem' },
    navigation: [
        {
            items: [
                {
                    label: 'Dashboard',
                    icon: 'heroicon-o-home',
                    url: 'http://x.test/dashboard',
                    active: true,
                },
            ],
        },
        {
            label: 'Master Data',
            collapsible: true,
            items: [
                {
                    label: 'Departments',
                    icon: 'heroicon-o-building-office-2',
                    url: 'http://x.test/departments',
                    badge: '3',
                    badgeColor: 'danger',
                },
                { label: 'Units', icon: 'heroicon-o-scale', url: 'http://x.test/units' },
            ],
        },
        {
            label: 'Reports',
            icon: 'heroicon-o-chart-bar',
            collapsible: true,
            items: [{ label: 'Sales', url: 'http://x.test/sales' }],
        },
    ],
    user: {
        name: 'Ann Lee',
        avatar: 'https://ui-avatars.com/api/?name=A+L&format=svg&color=FFFFFF&background=%2309090b',
        menu: [
            action('profile', {
                view: 'grouped',
                color: null,
                icon: 'heroicon-m-user-circle',
                url: 'http://localhost/admin/profile',
                mount: null,
            }),
            action('logout', {
                label: 'Sign out',
                view: 'grouped',
                color: null,
                icon: 'heroicon-m-arrow-left-end-on-rectangle',
                url: 'http://localhost/admin/logout',
                mount: null,
            }),
        ],
    },
};

const crumbs = [{ label: 'Departments', url: '/a' }, { label: 'Edit' }];

export const cases: Case[] = [
    form('text-input', [input('name', { helperText: 'Help text', maxLength: 100 }, { required: true })]),
    form(
        'text-input-affixes',
        [
            input(
                'price',
                {
                    numeric: true,
                    prefix: 'Rs',
                    suffix: '.00',
                    prefixIcon: 'heroicon-o-banknotes',
                    hint: 'Gross',
                    hintIcon: 'heroicon-m-question-mark-circle',
                    hintColor: 'danger',
                },
                {
                    actions: {
                        suffix: [action('calc', { view: 'iconButton', icon: 'heroicon-m-pencil-square', size: 'sm' })],
                    },
                },
            ),
        ],
        {},
        { 'data.price': ['The price field is required.'] },
    ),
    form('text-input-disabled', [
        input('code', { placeholder: 'Auto', readOnly: true, password: true, revealable: true }, { disabled: true }),
    ]),
    form('textarea', [field('Textarea', 'note', { rows: 3, columnSpan: 'full', placeholder: 'Note', autosize: true })]),
    form('checkbox', [field('Checkbox', 'agree', {}, { label: 'I agree' })]),
    form('toggle', [field('Toggle', 'active')], { active: true }),
    form('toggle-off-inline', [
        field('Toggle', 'active', { inline: false, onIcon: 'heroicon-m-check', offColor: 'danger' }),
    ]),
    form('radio', [field('Radio', 'pay', { descriptions: { cash: 'Notes' } }, { options })], { pay: 'cash' }),
    form('radio-inline-boolean', [
        field(
            'Radio',
            'pay',
            { inline: true, boolean: true },
            {
                options: [
                    [1, 'Yes'],
                    [0, 'No'],
                ],
            },
        ),
    ]),
    form(
        'checkbox-list',
        [field('CheckboxList', 'pays', { columns: 2, bulkToggleable: true, searchable: true }, { options })],
        { pays: [] },
    ),
    form(
        'toggle-buttons',
        [
            field(
                'ToggleButtons',
                'pay',
                { inline: true, icons: { cash: 'heroicon-o-banknotes' }, colors: { card: 'danger' } },
                { options },
            ),
        ],
        { pay: 'cash' },
    ),
    form('toggle-buttons-grouped', [field('ToggleButtons', 'pay', { grouped: true }, { options })]),
    form('select-native', [field('Select', 'pay', { native: true }, { options, required: true })]),
    form('select-searchable', [
        field('Select', 'pay', { searchable: true, native: false, multiple: true }, { options }),
    ]),
    form('select-grouped', [
        field('Select', 'pay', { native: true, prefixIcon: 'heroicon-o-banknotes' }, { options: [['Money', options]] }),
    ]),
    form('tags-input', [field('TagsInput', 'tags', { placeholder: 'New tag', suggestions: ['a'] })], { tags: ['x'] }),
    form('color-picker', [field('ColorPicker', 'color')]),
    form('date-picker', [field('DatePicker', 'day', { native: true })], { day: '2026-01-02' }),
    form('date-picker-native-false', [field('DateTimePicker', 'at', { native: false, seconds: false })]),
    form('date-time-picker', [field('DateTimePicker', 'at', { native: true }, { required: true })]),
    form('time-picker', [field('TimePicker', 'at', { native: true, seconds: false })]),
    form('file-upload', [field('FileUpload', 'logo', { image: true, disk: 'public', directory: 'logos' })]),
    form('one-time-code', [field('OneTimeCodeInput', 'code')]),
    form('hidden', [field('Hidden', 'id')]),
    form('placeholder', [field('Placeholder', 'total', { content: 'Rs 10.00' })]),
    form('view-field', [field('Placeholder', 'total', { hiddenLabel: true }, { html: '<b>bold</b>' })]),
    form(
        'repeater',
        [
            field(
                'Repeater',
                'items',
                {
                    columns: 2,
                    collapsible: true,
                    cloneable: true,
                    reorderable: true,
                    reorderableWithButtons: true,
                    deletable: true,
                    addable: true,
                    addActionLabel: 'Add to items',
                },
                {
                    itemActions: items('add', 'delete', 'clone', 'reorder', 'moveUp', 'moveDown'),
                    rows: ['0', '1'].map((key) => ({
                        key,
                        path: `data.items.${key}`,
                        label: 'Line',
                        children: [input('qty', {}, { key: `form.items.${key}.qty`, path: `data.items.${key}.qty` })],
                    })),
                },
            ),
        ],
        { items: { '0': { qty: 1 }, '1': { qty: 2 } } },
    ),
    form('repeater-empty', [
        field(
            'Repeater',
            'items',
            { addActionLabel: 'Add line', addable: true, deletable: true, reorderable: true },
            { rows: [], itemActions: items('add', 'delete', 'reorder') },
        ),
    ]),
    form(
        'repeater-simple',
        [
            field(
                'Repeater',
                'tags',
                { simple: true, addable: true, deletable: true, reorderable: true, addActionLabel: 'Add to tags' },
                {
                    itemActions: items('add', 'delete', 'reorder'),
                    rows: [
                        {
                            key: '0',
                            path: 'data.tags.0',
                            children: [
                                input(
                                    'tag',
                                    { hiddenLabel: true },
                                    { key: 'form.tags.0.tag', path: 'data.tags.0.tag' },
                                ),
                            ],
                        },
                    ],
                },
            ),
        ],
        { tags: { '0': { tag: 'a' } } },
    ),
    form(
        'repeater-table',
        [
            field(
                'Repeater',
                'items',
                {
                    addable: true,
                    deletable: true,
                    reorderable: true,
                    addActionLabel: 'Add to items',
                    tableColumns: [
                        { label: 'Item' },
                        { label: 'Qty', width: '100px', alignment: 'end', markAsRequired: true },
                    ],
                },
                {
                    itemActions: items('add', 'delete', 'reorder'),
                    rows: [
                        {
                            key: '0',
                            path: 'data.items.0',
                            children: [
                                input('item', {}, { key: 'form.items.0.item', path: 'data.items.0.item' }),
                                input('qty', {}, { key: 'form.items.0.qty', path: 'data.items.0.qty' }),
                            ],
                        },
                    ],
                },
            ),
        ],
        { items: { '0': { item: 'a', qty: 1 } } },
    ),

    form('section', [
        node(
            'Section',
            'details',
            { heading: 'Details', description: 'About it', icon: 'heroicon-o-cube', columns: 2 },
            {
                label: undefined,
                path: undefined,
                children: [input('a'), input('b', { columnSpan: 2 })],
            },
        ),
    ]),
    form('section-collapsed', [
        node(
            'Section',
            'more',
            { heading: 'More', collapsed: true, collapsible: true, compact: true },
            {
                label: undefined,
                path: undefined,
                children: [input('a')],
                actions: {
                    header: [action('x', { label: 'Do' })],
                    footer: [action('y')],
                },
            },
        ),
    ]),
    form('section-plain', [
        node('Section', 'plain', { secondary: true }, { label: undefined, path: undefined, children: [input('a')] }),
    ]),
    form('grid-group', [
        node(
            'Grid',
            'grid',
            { columns: 3 },
            {
                label: undefined,
                path: undefined,
                children: [
                    node(
                        'Group',
                        'group',
                        { columnSpan: 2 },
                        {
                            label: undefined,
                            path: undefined,
                            children: [input('a')],
                        },
                    ),
                    input('b'),
                ],
            },
        ),
    ]),
    form('tabs', [
        node(
            'Tabs',
            'tabs',
            {},
            {
                label: 'Tabs',
                path: undefined,
                children: [
                    node(
                        'Tab',
                        'general',
                        { icon: 'heroicon-o-cube', badge: '2' },
                        {
                            path: undefined,
                            children: [input('a')],
                        },
                    ),
                    node('Tab', 'other', {}, { path: undefined, children: [input('b')] }),
                ],
            },
        ),
    ]),
    form('callout', [
        node(
            'Callout',
            'callout',
            {
                heading: 'Heads up',
                description: 'Careful',
                status: 'warning',
                color: 'warning',
                icon: 'heroicon-o-exclamation-circle',
            },
            { label: undefined, path: undefined },
        ),
    ]),
    form('text', [
        node('Text', 'plain', { content: 'Plain words', color: 'gray' }, { label: undefined, path: undefined }),
        node(
            'Text',
            'badge',
            { content: 'Badge', badge: true, color: 'success' },
            { label: undefined, path: undefined },
        ),
    ]),
    form('actions', [
        node(
            'Actions',
            'actions',
            {},
            {
                label: undefined,
                path: undefined,
                actions: { items: [action('a', { label: 'Primary' }), action('b', { color: 'gray', outlined: true })] },
            },
        ),
    ]),

    form('entries', [
        node('TextEntry', 'name', {}, { cell: { type: 'TextEntry', wrap: true, items: [{ text: 'Tea' }] } }),
        node(
            'TextEntry',
            'price',
            {},
            {
                cell: {
                    type: 'TextEntry',
                    wrap: true,
                    badge: true,
                    items: [{ text: '12.5', color: 'success', icon: 'heroicon-m-check' }],
                },
            },
        ),
        node(
            'TextEntry',
            'none',
            { helperText: 'Note' },
            { cell: { type: 'TextEntry', wrap: true, items: [], placeholder: '-' } },
        ),
        node(
            'TextEntry',
            'list',
            {},
            {
                cell: {
                    type: 'TextEntry',
                    wrap: true,
                    listWithLineBreaks: true,
                    bulleted: true,
                    items: [{ text: 'a' }, { text: 'b' }],
                },
            },
        ),
        node(
            'TextEntry',
            'tags',
            {},
            {
                cell: {
                    type: 'TextEntry',
                    wrap: true,
                    badge: true,
                    items: [
                        { text: 'x', color: 'primary' },
                        { text: 'y', color: 'primary' },
                    ],
                },
            },
        ),
        node(
            'TextEntry',
            'note',
            {},
            {
                cell: {
                    type: 'TextEntry',
                    wrap: true,
                    prefix: 'Rs ',
                    suffix: ' only',
                    items: [{ text: 'Plain', color: 'danger', icon: 'heroicon-m-check', iconColor: 'success' }],
                },
            },
        ),
        node(
            'IconEntry',
            'on',
            {},
            {
                cell: { type: 'IconEntry', wrap: true, items: [{ icon: 'heroicon-o-check-circle', color: 'success' }] },
            },
        ),
        node('KeyValueEntry', 'pairs', {}, { pairs: [['k', 'v']] }),
        node(
            'TextEntry',
            'site',
            {},
            {
                cell: {
                    type: 'TextEntry',
                    wrap: true,
                    url: 'http://x.test',
                    newTab: true,
                    weight: 'bold',
                    size: 'lg',
                    items: [{ text: 'Site', color: 'primary', copy: 'Site' }],
                },
            },
        ),
    ]),
    form('repeatable-entry', [
        node(
            'RepeatableEntry',
            'lines',
            { columns: 2 },
            {
                rows: [
                    {
                        key: '0',
                        path: 'record.lines.0',
                        children: [
                            node(
                                'TextEntry',
                                'a',
                                {},
                                { cell: { type: 'TextEntry', wrap: true, items: [{ text: 'x' }] } },
                            ),
                        ],
                    },
                ],
            },
        ),
    ]),

    { name: 'buttons', actions: [action('demo', { label: 'Save', icon: 'heroicon-m-check', badge: '3' })] },
    {
        name: 'link',
        actions: [
            action('demo', {
                label: 'Open',
                view: 'link',
                url: 'http://x.test',
                newTab: true,
                icon: 'heroicon-m-eye',
                color: 'gray',
                mount: null,
            }),
        ],
    },
    {
        name: 'icon-button',
        actions: [
            action('demo', {
                label: 'Delete',
                view: 'iconButton',
                icon: 'heroicon-m-trash',
                color: 'danger',
                tooltip: 'Delete it',
            }),
        ],
    },
    { name: 'badge-action', actions: [action('demo', { label: 'New', view: 'badge', color: 'info' })] },
    {
        name: 'button-disabled',
        actions: [action('demo', { label: 'No', disabled: true, size: 'sm', color: 'warning' })],
    },
    {
        name: 'action-group',
        actions: [
            {
                type: 'group',
                name: 'group',
                label: 'Actions',
                view: 'iconButton',
                icon: 'heroicon-m-ellipsis-vertical',
                actions: [
                    action('view', { view: 'grouped', color: null, icon: 'heroicon-m-eye' }),
                    action('delete', { view: 'grouped', color: 'danger' }),
                ],
            },
        ],
    },
    {
        name: 'modal-confirm',
        modals: [
            {
                name: 'demo',
                heading: 'Delete thing',
                description: 'Sure?',
                icon: 'heroicon-o-trash',
                iconColor: 'danger',
                width: 'md',
                alignment: 'center',
                submit: { label: 'Confirm', color: 'danger' },
                cancel: { label: 'Cancel' },
            },
        ],
    },
    {
        name: 'modal-form',
        modals: [
            {
                name: 'demo',
                heading: 'Edit',
                width: 'lg',
                slideOver: true,
                form: [input('name', {}, { key: 'mountedActionSchema0.name', path: 'mountedActions.0.data.name' })],
                submit: { label: 'Submit', color: 'primary' },
                cancel: { label: 'Cancel' },
            },
        ],
    },

    { name: 'table', table },
    {
        name: 'table-full',
        state: { tableFilters: { active: { value: null }, kind: { value: 'a' } }, selectedTableRecords: [] },
        table: {
            ...table,
            heading: 'Products',
            descriptionHtml: 'All',
            striped: true,
            selectable: true,
            headerActions: [action('create', { label: 'New' })],
            filters: {
                layout: 'aboveContentCollapsible',
                columns: { default: 1, sm: 2, lg: 3, xl: 4, '2xl': 5 },
                form: [
                    filter(
                        'active',
                        'Active',
                        [
                            ['1', 'Yes'],
                            ['0', 'No'],
                        ],
                        '-',
                    ),
                    filter('kind', 'Kind', [['a', 'A']], 'All'),
                ],
                indicators: [{ filter: 'kind', field: 'value', label: 'Kind: A' }],
            },
            bulkActions: [
                {
                    type: 'bulkGroup',
                    name: 'bulk',
                    label: 'Bulk actions',
                    icon: 'heroicon-m-ellipsis-vertical',
                    actions: [action('delete', { view: 'grouped', color: 'danger' })],
                },
            ],
            toggleableColumns: [{ name: 'status', label: 'Status', visible: true }],
            columns: [
                ...columns,
                { name: 'status', label: 'Status' },
                { name: 'on', label: 'On' },
                { name: 'kind', label: 'Kind' },
            ],
            rows: [fullRow('1', 'Tea', '12.5', true, 'open', 'a'), fullRow('2', 'Coffee', '20', false, 'closed', 'b')],
        },
    },
    {
        name: 'table-empty',
        table: {
            ...table,
            rows: [],
            pagination: null,
            empty: {
                heading: 'No records',
                description: 'Nothing',
                icon: 'heroicon-o-x-mark',
                actions: [action('create')],
            },
        },
    },
    {
        name: 'table-groups',
        table: {
            ...table,
            rows: [
                { ...table.rows[0], group: { key: 'open', title: 'Status: open' } },
                { ...table.rows[1], group: { key: 'closed', title: 'Status: closed' } },
            ],
        },
    },

    {
        name: 'stats',
        widget: {
            type: 'widget',
            kind: 'stats',
            columnSpan: 'full',
            heading: 'Today',
            stats: [
                {
                    label: 'Sales',
                    value: 'Rs 10',
                    description: 'Up',
                    descriptionIcon: 'heroicon-m-arrow-trending-up',
                    color: 'success',
                    chart: [1, 3, 2],
                    icon: 'heroicon-o-banknotes',
                },
                { label: 'Bills', value: '4', url: 'http://x.test' },
            ],
        },
    },
    {
        name: 'chart',
        state: { filter: 'week' },
        widget: {
            type: 'widget',
            kind: 'chart',
            heading: 'Sales',
            description: 'By day',
            chartType: 'line',
            filters: [
                ['week', 'Week'],
                ['month', 'Month'],
            ],
            data: { labels: ['a'], datasets: [{ data: [1] }] },
        },
    },
    {
        name: 'notification',
        notification: {
            id: 'n',
            title: 'Saved',
            body: 'All good',
            status: 'success',
            actions: [{ label: 'See', url: 'http://x.test' }],
        },
    },
    { name: 'sidebar', shell: 'sidebar', panel: shell },
    { name: 'topbar', shell: 'topbar', panel: shell },
    { name: 'breadcrumbs', breadcrumbs: crumbs },
    {
        name: 'page-header',
        header: {
            heading: 'Edit Department',
            subheading: 'Sub',
            breadcrumbs: crumbs,
            headerActions: [action('delete', { color: 'danger' })],
        },
    },
];
