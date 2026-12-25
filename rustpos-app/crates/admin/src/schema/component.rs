//! Form fields, infolist entries and layout components, which all build a [`Component`].

use std::sync::Arc;

use laravel::db::Condition;
use serde::Serialize;
use serde_json::{Map, Value, json};

use data::services::cost_tracking;
use data::tenancy::Scoped;

use crate::action::Action;
use crate::cx::Cx;
use crate::dynamic::{Boxed, Dynamic, Hook, IntoDynamic, hook};
use crate::props::{Props, dynamic, flags, setters};
use crate::query::{IntoQueryHook, Query, QueryHook};
use crate::value::State;

/// The Filament class of a component.
#[derive(Clone, Copy, Debug, PartialEq, Eq, Hash, Serialize)]
pub enum Kind {
    // Fields.
    Checkbox,
    CheckboxList,
    ColorPicker,
    DatePicker,
    DateTimePicker,
    FileUpload,
    Hidden,
    OneTimeCodeInput,
    Placeholder,
    Radio,
    Repeater,
    Select,
    TagsInput,
    Textarea,
    TextInput,
    TimePicker,
    Toggle,
    ToggleButtons,
    ViewField,
    // Entries.
    IconEntry,
    KeyValueEntry,
    RepeatableEntry,
    TextEntry,
    ViewEntry,
    // Layout.
    Actions,
    Callout,
    Fieldset,
    Flex,
    Form,
    Grid,
    Group,
    Section,
    Tab,
    Tabs,
    Text,
    View,
    /// The resource's table, or a relation manager's: `EmbeddedTable`.
    EmbeddedTable,
    /// A widget, or another screen, inside this one: `Livewire::make()`.
    Embedded,
}

impl Kind {
    /// Whether it's a form field, whose state is validated and saved.
    pub fn is_field(self) -> bool {
        (self as u8) <= (Self::ViewField as u8) && !self.is_entry()
    }

    /// Whether it only shows a value. Filament's `Placeholder` is a `TextEntry`.
    pub fn is_entry(self) -> bool {
        self == Self::Placeholder || ((Self::IconEntry as u8)..=(Self::ViewEntry as u8)).contains(&(self as u8))
    }

    /// Whether its state is several values.
    pub fn is_list(self) -> bool {
        matches!(self, Self::CheckboxList | Self::TagsInput | Self::Repeater)
    }
}

/// The components inside another: given directly, or by a closure.
#[derive(Clone)]
pub enum Children {
    Fixed(Arc<Vec<Component>>),
    Closure(Hook<Vec<Component>>),
}

impl Children {
    pub async fn get(&self, cx: &Cx) -> laravel::Result<Vec<Component>> {
        Ok(Arc::unwrap_or_clone(self.shared(cx).await?))
    }

    pub(crate) async fn shared(&self, cx: &Cx) -> laravel::Result<Arc<Vec<Component>>> {
        match self {
            Self::Fixed(components) => Ok(components.clone()),
            Self::Closure(closure) => Ok(Arc::new(closure(cx.clone()).await?)),
        }
    }

    pub(crate) fn is_empty(&self) -> bool {
        matches!(self, Self::Fixed(components) if components.is_empty())
    }
}

/// What `schema(..)` accepts: components, or `|cx: Cx| async move { Ok(vec![..]) }`.
pub trait IntoChildren<Marker> {
    fn into_children(self) -> Children;
}

pub struct FixedChildren;
pub struct ClosureChildren;

impl<I: IntoIterator<Item = Component>> IntoChildren<FixedChildren> for I {
    fn into_children(self) -> Children {
        Children::Fixed(Arc::new(self.into_iter().collect()))
    }
}

impl<F, Fut> IntoChildren<ClosureChildren> for F
where
    F: Fn(Cx) -> Fut + Send + Sync + 'static,
    Fut: Future<Output = laravel::Result<Vec<Component>>> + Send + 'static,
{
    fn into_children(self) -> Children {
        Children::Closure(hook(self))
    }
}

/// A `->relationship(..)`: the model's relation, by its PHP name.
#[derive(Clone)]
pub struct Relationship {
    pub name: String,
    pub title: Option<String>,
    pub query: Option<QueryHook>,
    /// What each row of a many-to-many table also has: `->withPivotValue('is_exempt', false)`.
    pub pivot: Map<String, Value>,
    pub has_pivot_timestamps: bool,
}

/// A `->unique(..)`. The record itself is left out, as Filament does by default.
#[derive(Clone, Default)]
pub struct Unique {
    /// The table, or the form's own model's.
    pub table: Option<&'static str>,
    /// The column, or the field's name.
    pub column: Option<String>,
    pub condition: Option<Arc<dyn Fn(Cx) -> Boxed<Condition> + Send + Sync>>,
    pub keep_record: bool,
}

impl Unique {
    pub fn on<M: Scoped>() -> Self {
        Self {
            table: Some(M::META.table),
            ..Self::default()
        }
    }

    #[must_use]
    pub fn column(mut self, column: impl Into<String>) -> Self {
        self.column = Some(column.into());
        self
    }

    /// `modifyRuleUsing: fn ($rule) => $rule->where(..)`.
    #[must_use]
    pub fn filter<F, Fut>(mut self, condition: F) -> Self
    where
        F: Fn(Cx) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Condition>> + Send + 'static,
    {
        self.condition = Some(Arc::new(move |cx| Box::pin(condition(cx))));
        self
    }

    /// `ignoreRecord: false`.
    #[must_use]
    pub fn including_record(mut self) -> Self {
        self.keep_record = true;
        self
    }
}

/// Laravel's `Password` rule: `Password::min(12).mixed_case().numbers().uncompromised()`.
#[derive(Clone, Copy, Debug, Default, PartialEq, Eq)]
pub struct Password {
    pub min: usize,
    pub needs_letters: bool,
    pub needs_mixed_case: bool,
    pub needs_numbers: bool,
    pub needs_symbols: bool,
    pub is_uncompromised: bool,
}

impl Password {
    pub fn min(size: usize) -> Self {
        Self {
            min: size.max(1),
            ..Self::default()
        }
    }

    #[must_use]
    pub fn letters(self) -> Self {
        Self {
            needs_letters: true,
            ..self
        }
    }

    #[must_use]
    pub fn mixed_case(self) -> Self {
        Self {
            needs_mixed_case: true,
            ..self
        }
    }

    #[must_use]
    pub fn numbers(self) -> Self {
        Self {
            needs_numbers: true,
            ..self
        }
    }

    #[must_use]
    pub fn symbols(self) -> Self {
        Self {
            needs_symbols: true,
            ..self
        }
    }

    /// Asks haveibeenpwned.com whether the password has leaked, as Laravel does.
    #[must_use]
    pub fn uncompromised(self) -> Self {
        Self {
            is_uncompromised: true,
            ..self
        }
    }
}

/// A validation rule. A component runs them in the order of its builder's calls, as Filament does.
#[derive(Clone)]
pub enum Rule {
    /// A method such as `min_value(..)`, by the property that it set.
    Property(&'static str),
    /// Laravel rules: `"integer|min:1"`.
    Text(Dynamic),
    Password(Password),
    /// A closure rule: the message when the state isn't valid.
    Check(Hook<Option<String>>),
    Unique(Unique),
}

/// What runs with a component's state.
#[derive(Clone, Default)]
pub struct Hooks {
    /// `->state(..)` and `->getStateUsing(..)`: where an entry's value comes from.
    pub state: Option<Dynamic>,
    pub default: Option<Dynamic>,
    pub format: Option<Dynamic>,
    pub after_hydrated: Option<Hook<()>>,
    pub after_updated: Vec<Hook<()>>,
    pub dehydrate: Option<Dynamic>,
    /// Finds a select's options for the typed text, which is the closure's `cx.state()`.
    pub search: Option<Dynamic>,
    /// The label of a chosen value, `cx.state()`, that isn't one of the options.
    pub option_label: Option<Dynamic>,
    pub option_labels: Option<Dynamic>,
    /// The label of a relationship's row, which is `cx.record()`.
    pub record_label: Option<Dynamic>,
    pub create_option: Option<Hook<Value>>,
    /// A repeater's `mutateRelationshipDataBeforeCreateUsing`; the row is `cx.state()`.
    pub before_row_create: Option<Hook<Value>>,
    /// `mutateDehydratedStateUsing`.
    pub mutate_dehydrated: Option<Hook<Value>>,
    pub load_relationship: Option<Hook<()>>,
    pub save_relationship: Option<Hook<()>>,
}

/// One component of a schema. Its methods have the names of Filament's; a `->flag(condition)` is
/// `flag_when(condition)` here, as Rust has no optional arguments.
#[derive(Clone)]
pub struct Component {
    pub kind: Kind,
    /// The field's or entry's name, which is its state path within the schema.
    pub name: Option<String>,
    /// `->statePath(..)` of a layout component.
    pub state_path: Option<String>,
    pub props: Props,
    pub children: Children,
    pub hooks: Hooks,
    pub rules: Vec<Rule>,
    pub relationship: Option<Relationship>,
    /// Actions by where they show: `prefix`, `suffix`, `hint`, `header`, `footer`, `items`.
    pub actions: Vec<(&'static str, Action)>,
    /// `->createOptionForm(..)`.
    pub option_form: Option<Children>,
    /// `->createOptionAction(..)`: how the button and its modal look.
    pub option_action: Option<Action>,
}

macro_rules! named {
    ($($(#[$doc:meta])* $kind:ident),+ $(,)?) => {$(
        $(#[$doc])*
        pub struct $kind;

        impl $kind {
            /// A component for the state at `name`.
            pub fn make(name: impl Into<String>) -> Component {
                Component { name: Some(name.into()), ..Component::new(Kind::$kind) }.configured()
            }
        }
    )+};
}

/// Methods that add a rule and take its value.
macro_rules! rule_setters {
    ($($(#[$doc:meta])* $method:ident => $name:literal;)+) => {$(
        $(#[$doc])*
        #[must_use]
        pub fn $method<Marker>(self, value: impl IntoDynamic<Marker>) -> Self {
            self.prop($name, value).ruled($name)
        }
    )+};
}

/// Flags that add a rule.
macro_rules! rule_flags {
    ($($(#[$doc:meta])* $method:ident, $when:ident => $name:literal;)+) => {$(
        $(#[$doc])*
        #[must_use]
        pub fn $method(self) -> Self {
            self.$when(true)
        }

        #[must_use]
        pub fn $when<Marker>(self, condition: impl IntoDynamic<Marker>) -> Self {
            self.prop($name, condition).ruled($name)
        }
    )+};
}

macro_rules! layouts {
    ($($(#[$doc:meta])* $kind:ident),+ $(,)?) => {$(
        $(#[$doc])*
        pub struct $kind;

        impl $kind {
            pub fn make<Marker>(components: impl IntoChildren<Marker>) -> Component {
                Component::new(Kind::$kind).schema(components)
            }
        }
    )+};
}

macro_rules! headed {
    ($($(#[$doc:meta])* $kind:ident => $prop:literal),+ $(,)?) => {$(
        $(#[$doc])*
        pub struct $kind;

        impl $kind {
            pub fn make<Marker>(value: impl IntoDynamic<Marker>) -> Component {
                Component::new(Kind::$kind).prop($prop, value)
            }
        }
    )+};
}

named!(
    Checkbox,
    CheckboxList,
    ColorPicker,
    DatePicker,
    DateTimePicker,
    FileUpload,
    Hidden,
    OneTimeCodeInput,
    Placeholder,
    Radio,
    Repeater,
    Select,
    TagsInput,
    Textarea,
    TextInput,
    TimePicker,
    Toggle,
    ToggleButtons,
    ViewField,
    IconEntry,
    KeyValueEntry,
    RepeatableEntry,
    TextEntry,
    ViewEntry,
);
layouts!(
    /// Its children side by side; one with `prop("grow", false)` is as wide as it needs.
    Flex,
    Form,
    Group,
);
headed!(
    /// `Section::make('Heading')`; pass `()` for a section without one.
    Section => "heading",
    Callout => "heading",
    Fieldset => "label",
    /// `Grid::make(2)`.
    Grid => "columns",
    Tab => "label",
    Tabs => "label",
    Text => "content",
    /// A Jinja view of `resources/views`, by its Blade name.
    View => "view",
    /// A widget or screen inside this one, by its name in the panel.
    Embedded => "screen",
);

pub struct Actions;

impl Actions {
    pub fn make(actions: impl IntoIterator<Item = Action>) -> Component {
        actions
            .into_iter()
            .fold(Component::new(Kind::Actions), |component, action| {
                component.action("items", action)
            })
    }
}

impl Component {
    pub fn new(kind: Kind) -> Self {
        Self {
            kind,
            name: None,
            state_path: None,
            props: Props::default(),
            children: Children::Fixed(Arc::default()),
            hooks: Hooks::default(),
            rules: Vec::new(),
            relationship: None,
            actions: Vec::new(),
            option_form: None,
            option_action: None,
        }
    }

    /// What point-filament's `AppServiceProvider` sets on every component of a class.
    fn configured(self) -> Self {
        const COSTS: [&str; 6] = [
            "unit_cost",
            "batch_cost",
            "cost_override",
            "total_cost",
            "total_damage_cost",
            "value_at_risk",
        ];

        let component = match self.kind {
            Kind::TextInput | Kind::Textarea => self.autocomplete(false),
            // `Hidden::setUp()`.
            Kind::Hidden => self.prop("columnSpan", json!({ "default": "hidden" })),
            _ => self,
        };
        let is_cost = matches!(component.kind, Kind::TextInput | Kind::TextEntry)
            && component.name.as_deref().is_some_and(|name| COSTS.contains(&name));
        if !is_cost {
            return component;
        }

        component.hidden_when(|_: Cx| async { Ok(!cost_tracking::enabled().await?) })
    }

    /// The component's own part of its state path, when it has one.
    pub(crate) fn relative_path(&self) -> Option<&str> {
        self.state_path
            .as_deref()
            .or(self.name.as_deref())
            .filter(|path| !path.trim().is_empty())
    }

    /// Adds the rule that belongs to a property. Calling its method again only changes the value.
    fn ruled(mut self, name: &'static str) -> Self {
        let is_new = !self
            .rules
            .iter()
            .any(|rule| matches!(rule, Rule::Property(property) if *property == name));
        if is_new {
            self.rules.push(Rule::Property(name));
        }
        self
    }

    /// Sets a property that has no method.
    #[must_use]
    pub fn prop<Marker>(mut self, name: &'static str, value: impl IntoDynamic<Marker>) -> Self {
        self.props.set(name, dynamic(value));
        self
    }

    setters! {
        /// `->label(..)`. Without one, the label comes from the name: `customer_id` is "Customer".
        label => "label";
        /// `->label(JsContent::make(..))`: the browser works it out.
        label_js => "labelJs";
        helper_text => "helperText";
        hint => "hint";
        hint_color => "hintColor";
        hint_icon => "hintIcon";
        hint_icon_tooltip => "hintIconTooltip";
        placeholder => "placeholder";
        description => "description";
        descriptions => "descriptions";
        icon => "icon";
        icon_color => "iconColor";
        icons => "icons";
        color => "color";
        colors => "colors";
        size => "size";
        weight => "weight";
        font_family => "fontFamily";
        tooltip => "tooltip";
        prefix => "prefix";
        suffix => "suffix";
        prefix_icon => "prefixIcon";
        suffix_icon => "suffixIcon";
        /// The number of columns, or `{"default": 1, "md": 2}`.
        columns => "columns";
        /// The columns it takes, `"full"`, or `{"md": 2}`.
        column_span => "columnSpan";
        column_start => "columnStart";
        /// `[value, label]` pairs: see [`crate::value::pairs`].
        options => "options";
        disable_option_when => "disableOptionWhen";
        max_length => "maxLength";
        min_length => "minLength";
        add_action_label => "addActionLabel";
        item_label => "itemLabel";
        table_columns => "tableColumns";
        step => "step";
        rows => "rows";
        input_mode => "inputMode";
        input_type => "type";
        autocomplete => "autocomplete";
        datalist => "datalist";
        mask => "mask";
        directory => "directory";
        disk => "disk";
        visibility => "visibility";
        display_format => "displayFormat";
        timezone => "timezone";
        search_prompt => "searchPrompt";
        searching_message => "searchingMessage";
        no_options_message => "noOptionsMessage";
        no_search_results_message => "noSearchResultsMessage";
        options_limit => "optionsLimit";
        /// The entry's link. A text input that holds a URL is `url_input()`.
        url => "url";
        /// Browser-side conditions, in Filament's own JavaScript.
        visible_js => "visibleJs";
        hidden_js => "hiddenJs";
        after_state_updated_js => "afterStateUpdatedJs";
        extra_attributes => "extraAttributes";
        extra_input_attributes => "extraInputAttributes";
        extra_alpine_attributes => "extraAlpineAttributes";
        extra_field_wrapper_attributes => "extraFieldWrapperAttributes";
        view => "view";
        view_data => "viewData";
        content => "content";
        badge_text => "badge";
        badge_color => "badgeColor";
        /// The currency code, or a closure for one.
        money => "money";
        decimal_places => "decimalPlaces";
        true_icon => "trueIcon";
        false_icon => "falseIcon";
        true_color => "trueColor";
        false_color => "falseColor";
        limit => "limit";
        status => "status";
        id => "id";
        key => "key";
        vertical_alignment => "verticalAlignment";
        alignment => "alignment";
        validation_attribute => "validationAttribute";
        /// Messages by rule name: `{"required": ".."}`.
        validation_messages => "validationMessages";
        length => "length";
        regex => "regex";
        /// `->in([..])`: the values that a field accepts. Options have theirs by themselves.
        in_values => "in";
        after_label => "afterLabel";
        below_content => "belowContent";
        suggestions => "suggestions";
        /// What a text of several values is split by.
        separator => "separator";
        on_icon => "onIcon";
        off_icon => "offIcon";
        on_color => "onColor";
        off_color => "offColor";
    }

    rule_setters! {
        min_value => "minValue";
        max_value => "maxValue";
        max_size => "maxSize";
        min_items => "minItems";
        max_items => "maxItems";
        accepted_file_types => "acceptedFileTypes";
        min_date => "minDate";
        max_date => "maxDate";
        /// The other field's path, or a list of them.
        required_with => "requiredWith";
        /// `[path, value, ..]`.
        required_if => "requiredIf";
        same => "same";
        different => "different";
        gt => "gt";
        gte => "gte";
        lt => "lt";
        lte => "lte";
        after => "after";
        after_or_equal => "afterOrEqual";
        before => "before";
        before_or_equal => "beforeOrEqual";
    }

    flags! {
        required, required_when => "required";
        mark_as_required, mark_as_required_when => "markAsRequired";
        password, password_when => "password";
        revealable, revealable_when => "revealable";
        grouped, grouped_when => "grouped";
        contained, contained_when => "contained";
        aside, aside_when => "aside";
        autofocus, autofocus_when => "autofocus";
        read_only, read_only_when => "readOnly";
        hidden_label, hidden_label_when => "hiddenLabel";
        inline_label, inline_label_when => "inlineLabel";
        hidden, hidden_when => "hidden";
        /// `->visible()`; a condition is `visible_when(..)`.
        visible, visible_when => "visible";
        multiple, multiple_when => "multiple";
        searchable, searchable_when => "searchable";
        preload, preload_when => "preload";
        native, native_when => "native";
        selectable_placeholder, selectable_placeholder_when => "selectablePlaceholder";
        bulk_toggleable, bulk_toggleable_when => "bulkToggleable";
        inline, inline_when => "inline";
        boolean, boolean_when => "boolean";
        autosize, autosize_when => "autosize";
        seconds, seconds_when => "seconds";
        close_on_date_selection, close_on_date_selection_when => "closeOnDateSelection";
        store_files, store_files_when => "storeFiles";
        addable, addable_when => "addable";
        deletable, deletable_when => "deletable";
        reorderable, reorderable_when => "reorderable";
        reorderable_with_buttons, reorderable_with_buttons_when => "reorderableWithButtons";
        cloneable, cloneable_when => "cloneable";
        /// `->simple(..)`: the rows are single values.
        simple, simple_when => "simple";
        collapsible, collapsible_when => "collapsible";
        collapsed, collapsed_when => "collapsed";
        compact, compact_when => "compact";
        secondary, secondary_when => "secondary";
        badge, badge_when => "badge";
        copyable, copyable_when => "copyable";
        html, html_when => "html";
        bulleted, bulleted_when => "bulleted";
        list_with_line_breaks, list_with_line_breaks_when => "listWithLineBreaks";
        open_url_in_new_tab, open_url_in_new_tab_when => "openUrlInNewTab";
        dehydrated, dehydrated_when => "dehydrated";
        dehydrated_when_hidden, dehydrated_when_hidden_when => "dehydratedWhenHidden";
        /// Whether the field is saved, unless `dehydrated(..)` says otherwise.
        saved, saved_when => "saved";
    }

    rule_flags! {
        numeric, numeric_when => "numeric";
        email, email_when => "email";
        url_input, url_input_when => "urlInput";
        current_password, current_password_when => "currentPassword";
        alpha_dash, alpha_dash_when => "alphaDash";
        alpha_num, alpha_num_when => "alphaNum";
        accepted, accepted_when => "accepted";
        confirmed, confirmed_when => "confirmed";
        distinct, distinct_when => "distinct";
    }

    /// `->integer()`: a numeric field with the `integer` rule.
    #[must_use]
    pub fn integer(self) -> Self {
        self.integer_when(true)
    }

    #[must_use]
    pub fn integer_when<Marker>(self, condition: impl IntoDynamic<Marker>) -> Self {
        let condition = dynamic(condition);

        self.numeric_when(condition.clone())
            .prop("integer", condition)
            .ruled("integer")
    }

    /// `->nullable()`, which is `->required(false)`.
    #[must_use]
    pub fn nullable(self) -> Self {
        self.required_when(false)
    }

    #[must_use]
    pub fn nullable_when<Marker>(self, condition: impl IntoDynamic<Marker>) -> Self {
        self.required_when(dynamic(condition).negated())
    }

    /// `->tel()`, which replaces `regex(..)`.
    #[must_use]
    pub fn tel(self) -> Self {
        self.tel_when(true)
    }

    #[must_use]
    pub fn tel_when<Marker>(self, condition: impl IntoDynamic<Marker>) -> Self {
        let condition = dynamic(condition);
        let is_tel = condition.clone();

        self.prop("tel", condition).regex(move |cx: Cx| {
            let is_tel = is_tel.clone();
            async move {
                let is_tel = is_tel.get(&cx).await?.truthy();
                Ok(if is_tel { Value::from(TEL) } else { Value::Null })
            }
        })
    }

    /// `->image()`: any image, unless `accepted_file_types(..)` follows.
    #[must_use]
    pub fn image(self) -> Self {
        self.prop("image", true).accepted_file_types(vec!["image/*"])
    }

    /// `->defaultItems(2)`, in place of `default(..)`.
    #[must_use]
    pub fn default_items<Marker>(mut self, count: impl IntoDynamic<Marker>) -> Self {
        self.hooks.default = None;
        self.prop("defaultItems", count)
    }

    /// `->orderColumn('sort')`, which also lets the rows be dragged.
    #[must_use]
    pub fn order_column<Marker>(self, column: impl IntoDynamic<Marker>) -> Self {
        let column = dynamic(column);

        self.prop("orderColumn", column.clone()).reorderable_when(column)
    }

    /// `->searchable(['name', 'sku'])`: the columns that a relationship's search looks in.
    #[must_use]
    pub fn searchable_columns(self, columns: &'static [&'static str]) -> Self {
        self.searchable().prop("searchColumns", columns.to_vec())
    }

    #[must_use]
    pub fn column_span_full(self) -> Self {
        self.column_span("full")
    }

    /// `->disabled()`: a disabled field isn't saved, unless `dehydrated()` follows.
    #[must_use]
    pub fn disabled(self) -> Self {
        self.disabled_when(true)
    }

    #[must_use]
    pub fn disabled_when<Marker>(mut self, condition: impl IntoDynamic<Marker>) -> Self {
        let condition = dynamic(condition);
        self.props.set("disabled", condition.clone());
        self.props.set("saved", condition.negated());
        self
    }

    /// `->hiddenOn('create')`.
    #[must_use]
    pub fn hidden_on(self, operations: &'static [&'static str]) -> Self {
        self.hidden_when(move |cx: Cx| operations.contains(&cx.operation()))
    }

    #[must_use]
    pub fn visible_on(self, operations: &'static [&'static str]) -> Self {
        self.visible_when(move |cx: Cx| operations.contains(&cx.operation()))
    }

    /// `->disabledOn('edit')`.
    #[must_use]
    pub fn disabled_on(self, operations: &'static [&'static str]) -> Self {
        self.disabled_when(move |cx: Cx| operations.contains(&cx.operation()))
    }

    /// `->live()`: every change runs on the server at once.
    #[must_use]
    pub fn live(self) -> Self {
        self.prop("live", "change")
    }

    /// `->live(onBlur: true)`.
    #[must_use]
    pub fn live_on_blur(self) -> Self {
        self.prop("live", "blur")
    }

    /// `->live(debounce: 500)`.
    #[must_use]
    pub fn live_debounce(self, milliseconds: u32) -> Self {
        self.prop("live", milliseconds)
    }

    #[must_use]
    pub fn state_path(mut self, path: impl Into<String>) -> Self {
        self.state_path = Some(path.into());
        self
    }

    #[must_use]
    pub fn schema<Marker>(mut self, components: impl IntoChildren<Marker>) -> Self {
        self.children = components.into_children();
        self
    }

    /// `Tabs::make()->tabs([..])`.
    #[must_use]
    pub fn tabs<Marker>(self, tabs: impl IntoChildren<Marker>) -> Self {
        self.schema(tabs)
    }

    // State.

    /// `->state(..)` and `->getStateUsing(..)`.
    #[must_use]
    pub fn state<Marker>(mut self, value: impl IntoDynamic<Marker>) -> Self {
        self.hooks.state = Some(dynamic(value));
        self
    }

    #[must_use]
    pub fn default<Marker>(mut self, value: impl IntoDynamic<Marker>) -> Self {
        self.props.forget("defaultItems");
        self.hooks.default = Some(dynamic(value));
        self
    }

    /// The closure's `cx.state()` is the value to show. On a field it replaces
    /// `after_state_hydrated(..)`, as in Filament.
    #[must_use]
    pub fn format_state_using<Marker>(mut self, value: impl IntoDynamic<Marker>) -> Self {
        self.hooks.after_hydrated = None;
        self.hooks.format = Some(dynamic(value));
        self
    }

    /// The closure's `cx.state()` is the value to save.
    #[must_use]
    pub fn dehydrate_state_using<Marker>(mut self, value: impl IntoDynamic<Marker>) -> Self {
        self.hooks.dehydrate = Some(dynamic(value));
        self
    }

    #[must_use]
    pub fn after_state_hydrated<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Cx) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.hooks.format = None;
        self.hooks.after_hydrated = Some(hook(callback));
        self
    }

    /// The closure reads the new value from `cx.state()` and the one before from `cx.old()`.
    #[must_use]
    pub fn after_state_updated<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Cx) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<()>> + Send + 'static,
    {
        self.hooks.after_updated.push(hook(callback));
        self
    }

    #[must_use]
    pub fn mutate_dehydrated_state_using<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Cx) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Value>> + Send + 'static,
    {
        self.hooks.mutate_dehydrated = Some(hook(callback));
        self
    }

    // Selects.

    /// `->getSearchResultsUsing(..)`: the typed text is the closure's `cx.state()`.
    #[must_use]
    pub fn search_results_using<Marker>(mut self, options: impl IntoDynamic<Marker>) -> Self {
        self.hooks.search = Some(dynamic(options));
        self.searchable()
    }

    /// `->getOptionLabelUsing(..)`: the chosen value is the closure's `cx.state()`.
    #[must_use]
    pub fn option_label_using<Marker>(mut self, label: impl IntoDynamic<Marker>) -> Self {
        self.hooks.option_label = Some(dynamic(label));
        self
    }

    #[must_use]
    pub fn option_labels_using<Marker>(mut self, labels: impl IntoDynamic<Marker>) -> Self {
        self.hooks.option_labels = Some(dynamic(labels));
        self
    }

    /// `->getOptionLabelFromRecordUsing(..)`: the relationship's row is `cx.record()`.
    #[must_use]
    pub fn option_label_from_record_using<Marker>(mut self, label: impl IntoDynamic<Marker>) -> Self {
        self.hooks.record_label = Some(dynamic(label));
        self
    }

    /// `->relationship('customer', 'name')`: the relation's PHP name and the column to show. A
    /// repeater has no column: `relationship("items", None)`.
    #[must_use]
    pub fn relationship(mut self, name: impl Into<String>, title: impl Into<Option<&'static str>>) -> Self {
        self.relationship = Some(Relationship::new(name, title.into().map(str::to_owned)));
        if self.kind == Kind::Repeater {
            return self.dehydrated_when(false).reorderable_when(false);
        }
        self
    }

    /// The relation's `->withPivotValue(..)`, after `relationship(..)`.
    #[must_use]
    pub fn pivot_value(mut self, column: &str, value: impl Into<Value>) -> Self {
        if let Some(relationship) = &mut self.relationship {
            relationship.pivot.insert(column.to_owned(), value.into());
        }
        self
    }

    /// The relation's `->withTimestamps()`, after `relationship(..)`.
    #[must_use]
    pub fn pivot_timestamps(mut self) -> Self {
        if let Some(relationship) = &mut self.relationship {
            relationship.has_pivot_timestamps = true;
        }
        self
    }

    /// `->relationship(.., modifyQueryUsing: fn (Builder $query) => ..)`, after `relationship(..)`.
    #[must_use]
    pub fn relationship_query<M: Scoped, Marker>(mut self, query: impl IntoQueryHook<M, Marker>) -> Self {
        if let Some(relationship) = &mut self.relationship {
            relationship.query = Some(query.into_query_hook());
        }
        self
    }

    /// `->createOptionForm([..])` with `->createOptionUsing(..)`: the form's data is `cx.data()`,
    /// and the closure returns the new row's id.
    #[must_use]
    pub fn create_option<Marker, F, Fut>(mut self, form: impl IntoChildren<Marker>, create: F) -> Self
    where
        F: Fn(Cx) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Value>> + Send + 'static,
    {
        self.hooks.create_option = Some(hook(create));
        self.create_option_form(form)
    }

    /// `->createOptionForm([..])` alone: a relationship's row is made from the form's data.
    #[must_use]
    pub fn create_option_form<Marker>(mut self, form: impl IntoChildren<Marker>) -> Self {
        self.option_form = Some(form.into_children());
        self
    }

    /// `->createOptionAction(fn (Action $action) => $action->label('New customer'))`.
    #[must_use]
    pub fn create_option_action(mut self, change: impl FnOnce(Action) -> Action) -> Self {
        let action = self
            .option_action
            .take()
            .unwrap_or_else(|| Action::make("createOption"));
        self.option_action = Some(change(action));
        self
    }

    /// A repeater's `->mutateRelationshipDataBeforeCreateUsing(..)`: the row is `cx.state()`.
    #[must_use]
    pub fn mutate_row_before_create<F, Fut>(mut self, callback: F) -> Self
    where
        F: Fn(Cx) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Value>> + Send + 'static,
    {
        self.hooks.before_row_create = Some(hook(callback));
        self
    }

    // Validation.

    /// `->rules(['integer', 'min:1'])` as `rules("integer|min:1")`. A list keeps a `|` that belongs
    /// to a rule, and a closure's empty text is no rule. See also [`one_of`] and [`none_of`].
    #[must_use]
    pub fn rules<Marker>(mut self, rules: impl IntoDynamic<Marker>) -> Self {
        self.rules.push(Rule::Text(dynamic(rules)));
        self
    }

    /// A closure rule: `$fail('..')` is `Ok(Some("..".into()))`. The value is `cx.state()`.
    #[must_use]
    pub fn rule<F, Fut>(mut self, check: F) -> Self
    where
        F: Fn(Cx) -> Fut + Send + Sync + 'static,
        Fut: Future<Output = laravel::Result<Option<String>>> + Send + 'static,
    {
        self.rules.push(Rule::Check(hook(check)));
        self
    }

    /// `->rule(Password::min(12)->numbers())`.
    #[must_use]
    pub fn password_rule(mut self, password: Password) -> Self {
        self.rules.push(Rule::Password(password));
        self
    }

    /// `->unique(ignoreRecord: true)`: use `unique(Unique::default())`, or with a table or filter.
    #[must_use]
    pub fn unique(mut self, unique: Unique) -> Self {
        self.rules.push(Rule::Unique(unique));
        self
    }

    // Dates and texts of an entry.

    /// `->date()`, in the default format.
    #[must_use]
    pub fn date(self) -> Self {
        self.prop("date", "M j, Y")
    }

    /// `->date('Y-m-d')` and `->dateTime('Y-m-d H:i')`: a PHP format.
    #[must_use]
    pub fn date_format(self, format: &'static str) -> Self {
        self.prop("date", format)
    }

    #[must_use]
    pub fn date_time(self) -> Self {
        self.prop("date", "M j, Y H:i:s")
    }

    // Actions.

    #[must_use]
    pub fn suffix_action(self, action: Action) -> Self {
        self.action("suffix", action)
    }

    #[must_use]
    pub fn prefix_action(self, action: Action) -> Self {
        self.action("prefix", action)
    }

    #[must_use]
    pub fn hint_action(self, action: Action) -> Self {
        self.action("hint", action)
    }

    #[must_use]
    pub fn header_actions(self, actions: impl IntoIterator<Item = Action>) -> Self {
        actions
            .into_iter()
            .fold(self, |component, action| component.action("header", action))
    }

    #[must_use]
    pub fn footer_actions(self, actions: impl IntoIterator<Item = Action>) -> Self {
        actions
            .into_iter()
            .fold(self, |component, action| component.action("footer", action))
    }

    #[must_use]
    pub fn action(mut self, place: &'static str, action: Action) -> Self {
        self.actions.push((place, action));
        self
    }
}

/// The pattern of `->tel()`.
const TEL: &str = r"/^[+]*[(]{0,1}[0-9]{1,4}[)]{0,1}[-\s\.\/0-9]*$/";

fn quoted(name: &str, values: impl IntoIterator<Item = impl ToString>) -> String {
    let values: Vec<_> = values
        .into_iter()
        .map(|value| format!("\"{}\"", value.to_string().replace('"', "\"\"")))
        .collect();

    format!("{name}:{}", values.join(","))
}

/// `Rule::in($values)`, for `rules(..)`.
pub fn one_of(values: impl IntoIterator<Item = impl ToString>) -> String {
    quoted("in", values)
}

/// `Rule::notIn($values)`.
pub fn none_of(values: impl IntoIterator<Item = impl ToString>) -> String {
    quoted("not_in", values)
}

impl Relationship {
    pub(crate) fn new(name: impl Into<String>, title: Option<String>) -> Self {
        Self {
            name: name.into(),
            title,
            query: None,
            pivot: Map::new(),
            has_pivot_timestamps: false,
        }
    }

    /// A relation's rows, limited by its closure.
    pub async fn limit(&self, cx: &Cx, query: Query) -> laravel::Result<Query> {
        match &self.query {
            Some(closure) => closure(cx.clone(), query).await,
            None => Ok(query),
        }
    }
}
