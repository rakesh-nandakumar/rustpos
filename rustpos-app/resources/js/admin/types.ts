/** The JSON trees of `crates/admin/KIT.md`. */

export type Json = string | number | boolean | null | Json[] | { [key: string]: Json };
export type State = { [key: string]: Json };
export type Errors = Record<string, string[]>;
export type Color = string | null;
/** `[value, label]`, or `[group label, [[value, label]]]`. */
export type Option = [string | number, string] | [string, [string | number, string][]];
export type Columns = number | Partial<Record<Breakpoint, number | 'full' | 'hidden'>>;
export type Breakpoint = 'default' | 'sm' | 'md' | 'lg' | 'xl' | '2xl';
export type Alignment = 'start' | 'center' | 'end' | 'left' | 'right' | 'justify' | 'between';
export type Attributes = Record<string, string | number | boolean | null>;

export interface ComponentProps {
    live?: 'change' | 'blur' | number;
    columns?: Columns;
    columnSpan?: Columns | 'full';
    columnStart?: Columns;
    helperText?: string;
    hint?: string;
    hintColor?: Color;
    hintIcon?: string;
    hintIconTooltip?: string;
    placeholder?: string;
    description?: string;
    descriptions?: Record<string, string> | [string | number, string][];
    heading?: string;
    label?: string;
    content?: string;
    icon?: string;
    iconColor?: Color;
    icons?: Record<string, string>;
    color?: Color;
    colors?: Record<string, string>;
    size?: string;
    weight?: string;
    fontFamily?: string;
    tooltip?: string;
    prefix?: string;
    suffix?: string;
    prefixIcon?: string;
    suffixIcon?: string;
    maxLength?: number;
    minLength?: number;
    minValue?: number | string;
    maxValue?: number | string;
    maxSize?: number;
    minItems?: number;
    maxItems?: number;
    addActionLabel?: string;
    itemLabel?: string;
    tableColumns?: {
        label: string;
        width?: string;
        alignment?: Alignment;
        markAsRequired?: boolean;
        hiddenLabel?: boolean;
    }[];
    step?: number | string;
    rows?: number;
    inputMode?: string;
    type?: string;
    autocomplete?: string | boolean;
    datalist?: string[];
    mask?: string;
    acceptedFileTypes?: string[];
    directory?: string;
    disk?: string;
    minDate?: string;
    maxDate?: string;
    displayFormat?: string;
    timezone?: string;
    searchPrompt?: string;
    searchingMessage?: string;
    noOptionsMessage?: string;
    noSearchResultsMessage?: string;
    optionsLimit?: number;
    url?: string;
    labelJs?: string;
    visibleJs?: string;
    hiddenJs?: string;
    afterStateUpdatedJs?: string;
    extraAttributes?: Attributes;
    extraInputAttributes?: Attributes;
    extraAlpineAttributes?: Attributes;
    extraFieldWrapperAttributes?: Attributes;
    badge?: boolean | string | number;
    badgeColor?: Color;
    trueIcon?: string;
    falseIcon?: string;
    trueColor?: Color;
    falseColor?: Color;
    status?: string;
    id?: string;
    alignment?: Alignment;
    verticalAlignment?: string;
    markAsRequired?: boolean;
    readOnly?: boolean;
    autofocus?: boolean;
    hiddenLabel?: boolean;
    contained?: boolean;
    dense?: boolean;
    from?: string;
    grow?: boolean;
    inlineLabel?: boolean;
    multiple?: boolean;
    searchable?: boolean;
    preload?: boolean;
    native?: boolean;
    selectablePlaceholder?: boolean;
    bulkToggleable?: boolean;
    inline?: boolean;
    boolean?: boolean;
    autosize?: boolean;
    seconds?: boolean;
    closeOnDateSelection?: boolean;
    image?: boolean;
    numeric?: boolean;
    integer?: boolean;
    email?: boolean;
    tel?: boolean;
    urlInput?: boolean;
    password?: boolean;
    revealable?: boolean;
    addable?: boolean;
    deletable?: boolean;
    reorderable?: boolean;
    reorderableWithButtons?: boolean;
    cloneable?: boolean;
    simple?: boolean;
    collapsible?: boolean;
    collapsed?: boolean;
    compact?: boolean;
    secondary?: boolean;
    copyable?: boolean;
    bulleted?: boolean;
    listWithLineBreaks?: boolean;
    openUrlInNewTab?: boolean;
    grouped?: boolean;
    onIcon?: string;
    offIcon?: string;
    onColor?: Color;
    offColor?: Color;
    suggestions?: string[];
    length?: number;
}

export type Kind =
    | 'Checkbox'
    | 'CheckboxList'
    | 'ColorPicker'
    | 'DatePicker'
    | 'DateTimePicker'
    | 'FileUpload'
    | 'Hidden'
    | 'OneTimeCodeInput'
    | 'Placeholder'
    | 'Radio'
    | 'Repeater'
    | 'Select'
    | 'TagsInput'
    | 'Textarea'
    | 'TextInput'
    | 'TimePicker'
    | 'Toggle'
    | 'ToggleButtons'
    | 'ViewField'
    | 'IconEntry'
    | 'KeyValueEntry'
    | 'RepeatableEntry'
    | 'TextEntry'
    | 'ViewEntry'
    | 'Actions'
    | 'Callout'
    | 'Fieldset'
    | 'Flex'
    | 'Form'
    | 'Grid'
    | 'Group'
    | 'Section'
    | 'Tab'
    | 'Tabs'
    | 'Text'
    | 'View'
    | 'EmbeddedTable'
    | 'Embedded';

export interface Row {
    key: string;
    path: string;
    label?: string | null;
    children: ComponentNode[];
    actions?: Record<string, Action[]>;
}

export interface ComponentNode {
    type: Kind;
    key: string;
    path?: string;
    label?: string;
    required?: boolean;
    disabled?: boolean;
    props?: ComponentProps;
    actions?: Record<string, Action[]>;
    children?: ComponentNode[];
    options?: Option[];
    selectedLabels?: [string | number, string][];
    rows?: Row[];
    itemActions?: Record<string, Action>;
    cell?: Cell;
    pairs?: [string, string][] | Record<string, string>;
    html?: string;
    table?: TableNode;
    screen?: ScreenData;
    lazy?: boolean;
}

export interface Mount {
    name: string;
    arguments?: { [key: string]: Json };
    context?: { [key: string]: Json };
}

export interface Action {
    type: 'action' | 'group' | 'bulkGroup';
    name: string;
    label: string;
    icon?: string;
    iconPosition?: 'before' | 'after';
    color?: Color;
    view?: 'button' | 'link' | 'iconButton' | 'grouped' | 'badge';
    size?: string;
    outlined?: boolean;
    disabled?: boolean;
    tooltip?: string | null;
    badge?: string | number | null;
    badgeColor?: Color;
    url?: string | null;
    newTab?: boolean;
    /** The id of the form that the button submits. */
    submit?: string | null;
    /** A method of the screen that a click calls. */
    call?: { method: string; arguments: Json[] } | null;
    script?: string | null;
    attributes?: Attributes;
    mount?: Mount | null;
    actions?: Action[];
}

export interface Modal {
    name: string;
    heading?: string;
    description?: string;
    icon?: string;
    iconColor?: Color;
    width?: string;
    slideOver?: boolean;
    alignment?: Alignment;
    contentHtml?: string | null;
    form?: ComponentNode[];
    columns?: Columns;
    submit?: { label: string; color?: Color } | null;
    cancel?: { label: string } | null;
    footerActions?: Action[];
    closeByClickingAway?: boolean;
}

export interface CellItem {
    text?: string | null;
    html?: string | null;
    color?: Color;
    icon?: string | null;
    iconColor?: Color;
    copy?: string | null;
}

export interface Cell {
    type: string;
    items?: CellItem[];
    placeholder?: string | null;
    badge?: boolean;
    size?: string | null;
    weight?: string | null;
    font?: string | null;
    wrap?: boolean;
    listWithLineBreaks?: boolean;
    bulleted?: boolean;
    lineClamp?: number | null;
    description?: string | null;
    descriptionAbove?: string | null;
    tooltip?: string | null;
    prefix?: string | null;
    suffix?: string | null;
    url?: string | null;
    newTab?: boolean;
    alignment?: Alignment;
    attributes?: Attributes;
    state?: Json;
    options?: Option[] | null;
    disabled?: boolean;
    html?: string | null;
}

export interface TableColumn {
    name: string;
    label: string;
    sortable?: boolean;
    searchable?: boolean;
    direction?: 'asc' | 'desc' | null;
    alignment?: Alignment;
    attributes?: Attributes;
}

export interface TableRow {
    key: string;
    url?: string | null;
    newTab?: boolean;
    action?: Mount | null;
    classes?: string;
    group?: { key: string; title: string; description?: string | null } | null;
    cells: Cell[];
    actions?: Action[];
    selectable?: boolean;
}

export interface Summary {
    label?: string;
    text: string;
}

export interface Pagination {
    page: number;
    perPage: number | 'all';
    options: (number | 'all')[];
    total: number;
    lastPage: number;
    extremeLinks?: boolean;
}

export interface TableNode {
    heading?: string | null;
    descriptionHtml?: string | null;
    headerActions?: Action[];
    search?: { placeholder: string } | null;
    filters?: {
        layout?: string;
        columns?: Columns;
        width?: string;
        deferred?: boolean;
        open?: boolean;
        path?: string;
        form: ComponentNode[];
        indicators?: { label: string; filter: string; field?: string | null }[];
    } | null;
    groups?: { value: string; label: string }[];
    toggleableColumns?: { name: string; label: string; visible: boolean }[];
    bulkActions?: Action[];
    selectable?: boolean;
    columns: TableColumn[];
    rows: TableRow[];
    /** The totals of each column; `label` is the plural name of the rows. */
    summaries?: { label: string; page?: Summary[][]; all: Summary[][] } | null;
    pagination?: Pagination | null;
    empty?: { heading: string; description?: string | null; icon?: string; actions?: Action[] } | null;
    poll?: string | null;
    striped?: boolean;
    reorderable?: boolean;
    contentHtml?: string | null;
}

export interface Stat {
    label: string;
    value: string | number;
    description?: string | null;
    descriptionIcon?: string | null;
    descriptionColor?: Color;
    color?: Color;
    icon?: string | null;
    chart?: number[] | null;
    chartColor?: Color;
    url?: string | null;
    openUrlInNewTab?: boolean;
    extraAttributes?: Attributes;
}

export interface PageTabs {
    active: string;
    items: { key: string; label: string; badge?: string | number | null; badgeColor?: Color; icon?: string | null }[];
}

export interface PageView {
    type: 'page';
    kind: string;
    title: string;
    heading?: string | null;
    subheading?: string | null;
    breadcrumbs?: { label: string; url?: string | null }[];
    headerActions?: Action[];
    headerWidgets?: ComponentNode[];
    headerWidgetsColumns?: Columns;
    footerWidgets?: ComponentNode[];
    footerWidgetsColumns?: Columns;
    tabs?: PageTabs | null;
    content?: ComponentNode[];
    formActions?: Action[];
    stickyFormActions?: boolean;
    submit?: string | null;
    relationManagers?: (PageTabs & { content: ComponentNode[] }) | null;
    subNavigation?: { label: string; url: string; active?: boolean; icon?: string }[];
    maxContentWidth?: string | null;
    /** The page's own view, which it shows in place of `content` and `formActions`. */
    html?: string | null;
    /** The screens inside `html`, each where an element has its key in `data-embedded`. */
    embedded?: ComponentNode[];
    modals?: Modal[];
}

export interface WidgetView {
    type: 'widget';
    kind: 'stats' | 'chart' | 'table' | 'html';
    heading?: string | null;
    description?: string | null;
    columnSpan?: Columns | 'full';
    columns?: Columns;
    stats?: Stat[];
    chartType?: string;
    data?: Json;
    options?: Json;
    maxHeight?: string | null;
    color?: Color;
    filters?: [string, string][] | null;
    poll?: string | null;
    table?: TableNode;
    html?: string | null;
    modals?: Modal[];
}

export interface RelationView {
    type: 'relationManager';
    content: ComponentNode[];
    modals?: Modal[];
}

export type View = PageView | WidgetView | RelationView;

export interface Notification {
    id?: string;
    title?: string | null;
    body?: string | null;
    status?: 'success' | 'warning' | 'danger' | 'info' | null;
    color?: Color;
    icon?: string | null;
    duration?: number | 'persistent' | null;
    actions?: { label: string; url: string; newTab?: boolean }[];
}

export interface Effects {
    notifications?: Notification[];
    redirect?: string | null;
    navigate?: boolean;
    download?: string | null;
    dispatches?: Json[];
    scripts?: string[];
    returns?: Json[];
}

export interface ScreenData {
    snapshot: string;
    checksum: string;
    view?: View | null;
    errors?: Errors;
    effects?: Effects;
}

export interface NavigationItem {
    label: string;
    icon?: string | null;
    activeIcon?: string | null;
    url: string;
    active?: boolean;
    newTab?: boolean;
    badge?: string | number | null;
    badgeColor?: Color;
    badgeTooltip?: string | null;
    children?: NavigationItem[];
}

export interface NavigationGroup {
    label?: string | null;
    icon?: string | null;
    collapsible?: boolean;
    collapsed?: boolean;
    items: NavigationItem[];
}

export interface Shell {
    id: string;
    url: string;
    brand: { name: string; logo?: string | null; logoHeight?: string | null; favicon?: string | null };
    css?: string;
    head?: string;
    navigation: NavigationGroup[];
    user?: { name: string; email?: string; avatar?: string; menu?: Action[] } | null;
    hooks?: Record<string, string>;
    notificationsUrl?: string | null;
    spa?: boolean;
    unsavedChangesAlerts?: boolean;
    /** The panel's own scripts, run once after Alpine has started. */
    scripts?: string[];
}
