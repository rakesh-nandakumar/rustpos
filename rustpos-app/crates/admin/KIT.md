# The admin kit

Filament 5's admin panel, in Rust and React. A resource describes its form, table and pages with builders that have Filament's names. The kit runs them and sends the browser a JSON tree, which one generic React renderer draws as **Filament's own HTML**: the same elements and `fi-*` classes, styled by the CSS that the PHP app compiled. A screen therefore has Rust code only, and no TSX.

The PHP app is the specification. When this file and `point-filament/vendor/filament` (v5.7.5) disagree about behaviour, Filament wins: read its source, not its docs or your memory.

## Files

| File | Holds |
|---|---|
| `src/schema/component.rs`, `action.rs`, `table/*.rs`, `resource.rs`, `page.rs`, `widget.rs`, `panel.rs` | The public builders and traits. Add a method when the PHP app uses one that's missing; don't change what's there without need, because other packages use it. |
| `src/cx.rs` | `Cx`: what a closure sees (`$get`, `$set`, `$record`, `$state`, `$data`, `$livewire`) and what the browser does afterwards |
| `src/record.rs`, `query.rs`, `registry.rs` | Models without their types |
| `src/screen.rs` | `Screen`: what a request talks to |
| `src/schema/{state,validation,render,relations}.rs` | **Forms package**: filling, reading, validating and drawing a schema |
| `src/table/{run,render}.rs`, `src/format.rs`, `crates/registry`, `migration/tools/gen-registry.php` | **Tables package** |
| `src/runtime/*.rs` | **Runtime package**: requests, snapshots, actions, pages, widgets, navigation |
| `resources/js/admin/**` | **React package** |

## Rust names for PHP's

- `->required()` is `.required()`; `->required(fn () => ..)` is `.required_when(|cx: Cx| ..)`. The same goes for every flag.
- A closure is `|cx: Cx| value`, or `|cx: Cx| async move { Ok(value) }` when it asks the database.
- `cx.state()` is `$state`, and also whatever single value a closure is about: the typed search, the sort direction, the repeater's row.
- Options are `pairs([("cash", "Cash")])`: a JSON list of `[value, label]`, so their order and their integer keys survive.
- A protected property of a PHP page (`$this->originalValues`) is `cx.keep("originalValues", ..)`; a public one is `cx.set_property(..)`, which the browser sees.
- An `HtmlString` that a closure returns is `value::html(..)`. It works for a cell's text, description and tooltip, and for a group's title; the node then has the property with `Html` after its name, and an item has `html`.
- An accessor (`getTotalAttribute`) isn't a column: give the column or entry a `state(..)`.
- `$record->customer` in a table's closure is `cx.related::<Customer>("customer")`, after `Table::with(["customer"])`.

## State

A screen's whole state is one JSON value, whose top-level names are Filament's Livewire properties:

| Property | Holds |
|---|---|
| `record` | the record's key on an edit or view page |
| `data` | the page's form |
| `mountedActions` | `[{"name", "arguments", "context", "data"}]`, the open modals from the outside in; `context` is `{"recordKey", "table": true, "bulk": true, "schemaComponent": "form.items"}`, with only what applies |
| `tableSearch`, `tableSort` (`"name:desc"`), `tableFilters`, `tableDeferredFilters`, `tableGrouping`, `tableColumnSearches` | table state |
| `tableRecordsPerPage`, `paginators.page`, `toggledTableColumns`, `selectedTableRecords` | table state |
| `activeTab`, `activeRelationManager` | tabs |
| anything else | the page's own public properties |

Repeater rows are kept by key (`data.items.<uuid>.quantity`), as Filament does; an object keeps its order.

## The requests

**Opening a page** is a normal GET. It renders the Inertia page `admin/Screen` with these props:

```json
{ "panel": Shell, "screen": Screen }
```

**Everything else** is `POST <panel url>/_screen`, as JSON, with the usual CSRF header:

```json
{
  "snapshot": "<the text the server sent>",
  "checksum": "<the hex text the server sent>",
  "updates": { "data.name": "Tea" },
  "calls": [{ "method": "save", "arguments": [] }]
}
```

It answers a `Screen`:

```json
{
  "snapshot": "{\"screen\":\"departments.edit\",\"params\":{},\"state\":{}}",
  "checksum": "hex HMAC-SHA256 of the snapshot with a key derived from APP_KEY",
  "view": View,
  "errors": { "data.name": ["The name field is required."] },
  "effects": {
    "notifications": [], "redirect": null, "navigate": false, "download": null,
    "dispatches": [], "scripts": [], "returns": []
  }
}
```

The browser keeps the parsed `state`, edits its copy, and sends the changed paths. A field with `live` sends at once (`"change"`), when it loses focus (`"blur"`) or after a pause (a number of milliseconds); any other field waits for the next request. Requests of one screen run one after another. The server applies `updates` in order, running `updated` hooks and `after_state_updated`, then `calls`, then renders. A wrong checksum is HTTP 419 with the message "This page has expired."; the browser then offers to reload, as Livewire does.

A file goes first to `POST <panel url>/_upload` (one `file`, at most 12 MB), which answers `{ "name": "…" }`; the field's value is then `livewire-file:<name>` until the form is saved. `GET <panel url>/_upload/<name>` shows an image that isn't saved yet: `Upload::temporary_url()`.

A widget, a relation manager and an embedded screen are screens of their own, inside the page's `view` as an `Embedded` node, with their own snapshot and requests. A lazy one has no `view` yet: the browser asks for it with an empty request.

### Methods that the kit answers

| Method | Arguments |
|---|---|
| `mountAction` | name, arguments, context |
| `callMountedAction` | arguments; submits the innermost modal |
| `unmountAction` | whether to close all of them |
| `create`, `createAnother`, `save` | of the page's form |
| `callSchemaComponent` | the component's key, a method, its arguments: `getSearchResults`, `getOptionLabels`, `loadStateFile`, `removeUploadedFile` |
| `sortTable`, `resetTableSort`, `resetTableFiltersForm`, `applyTableFilters`, `removeTableFilter`, `removeTableFilters`, `resetTableSearch` | as in Filament |
| `gotoPage`, `updateTableColumnState` (column, record key, value), `reorderTable`, `toggleTableColumn`, `getAllSelectableTableRecordKeys` | as in Filament |
| `$refresh` | nothing: it only renders |

A method that isn't one of these goes to the page's or widget's own `call(..)`. The kit refuses an action that's hidden, disabled or not authorized **when it's mounted and again when it's called**, whatever the browser sends.

What a method returns goes to `effects.returns`, in the order of `calls`. A `#[Renderless]` method of a page returns with `cx.answer(value)`: `view` is then null, and the browser keeps the one it has.

## The tree

A property that has no value is left out. Texts are plain unless the name ends in `Html`.

### Component node

```json
{
  "type": "TextInput",
  "key": "form.name",
  "path": "data.name",
  "label": "Name", "required": true, "disabled": false,
  "props": { "maxLength": 100, "helperText": "…", "live": "change", "columnSpan": "full" },
  "actions": { "suffix": [Action] },
  "children": [Node]
}
```

- `type` is a `Kind` of `schema/component.rs`. `props` has the properties by the names in the builders.
- A hidden component isn't in the tree. One with `visibleJs` or `hiddenJs` is, and the browser evaluates the expression with `$get`, `$set` and `$state`.
- A field's value is in the state at `path`; its messages are in `errors` at `path`.
- A `Select` also has `options`, or `selectedLabels` (`[[value, label]]`) when it searches on the server. Option groups are `[label, [[value, label]]]`.
- A `Repeater` has `rows`: `[{"key", "path", "label", "children": [Node], "actions": {..}}]`, and `itemActions` that work through `mountAction` with the repeater's key as `schemaComponent`: `add`, `delete`, `clone`, `moveUp`, `moveDown`, `reorder`.
- An entry has `cell`, as a table's cell below. A `RepeatableEntry` has `rows` like a repeater. A `KeyValueEntry` has `pairs`.
- `View`, `ViewField` and `ViewEntry` have `html`, drawn by the server from a Jinja view.
- `EmbeddedTable` has `table`; `Embedded` has `screen`, or `lazy: true`.

### Action node

```json
{
  "type": "action", "name": "delete", "label": "Delete", "icon": "heroicon-m-trash", "color": "danger",
  "view": "button", "size": "md", "outlined": false, "disabled": false, "tooltip": null,
  "url": null, "newTab": false, "submit": null, "script": null, "attributes": {},
  "mount": { "name": "delete", "arguments": {}, "context": { "recordKey": 7, "table": true } }
}
```

`view` is `button`, `link`, `iconButton`, `grouped` or `badge`. `type` is `group` for an `ActionGroup`, with `actions`. An action with a `url` is a link; one with `submit` submits that form; one with `script` runs it in the browser.

### Modal node

`view.modals` lists the open ones, from the outside in, as `mountedActions` does:

```json
{
  "name": "delete", "heading": "Delete department", "description": "…", "icon": "heroicon-o-trash",
  "iconColor": "danger", "width": "md", "slideOver": false, "alignment": "center",
  "contentHtml": null, "form": [Node], "columns": 2,
  "submit": { "label": "Delete", "color": "danger" }, "cancel": { "label": "Cancel" },
  "footerActions": [Action], "closeByClickingAway": true
}
```

### Table node

```json
{
  "heading": null, "descriptionHtml": null, "headerActions": [Action],
  "search": { "placeholder": "Search" },
  "filters": {
    "layout": "dropdown", "columns": 1, "width": "xs", "deferred": true, "path": "tableDeferredFilters",
    "form": [Node], "indicators": [{ "label": "Active: Yes", "filter": "is_active", "field": null }]
  },
  "groups": [{ "value": "…", "label": "…" }],
  "toggleableColumns": [{ "name": "…", "label": "…", "visible": true }],
  "bulkActions": [Action], "selectable": true,
  "columns": [{ "name": "name", "label": "Name", "sortable": true, "direction": "asc", "alignment": "start", "attributes": {} }],
  "rows": [{
    "key": "7", "url": "/acme/app/departments/7/edit", "newTab": false, "action": null, "classes": "",
    "group": { "key": "…", "title": "…", "description": null },
    "cells": [Cell], "actions": [Action], "selectable": true
  }],
  "summaries": { "label": "departments", "page": [[{ "label": "Sum", "text": "…" }], []], "all": [[…], []] },
  "pagination": { "page": 1, "perPage": 10, "options": [5, 10, 25, 50, "all"], "total": 42, "lastPage": 5, "extremeLinks": false },
  "empty": { "heading": "No departments yet", "description": "…", "icon": "heroicon-o-x-mark", "actions": [Action] },
  "poll": null, "striped": true, "contentHtml": null
}
```

### Cell

```json
{
  "type": "TextColumn",
  "items": [{ "text": "Tea", "html": null, "color": null, "icon": null, "iconColor": null, "copy": { "text": "Tea", "message": "Copied" } }],
  "placeholder": null, "badge": false, "size": null, "weight": null, "font": null, "wrap": false, "iconPosition": null,
  "listWithLineBreaks": false, "bulleted": false, "lineClamp": null,
  "description": null, "descriptionAbove": null, "tooltip": null,
  "url": null, "newTab": false, "alignment": "start", "attributes": {},
  "state": null, "options": null, "selectablePlaceholder": true, "disabled": false, "html": null
}
```

The server formats every text: money, numbers, dates, limits, with the prefix and suffix in it. A blank value has no `items`, only the `placeholder`. Several values that aren't badges or on lines of their own come as one item, joined with commas. An `IconColumn`'s items have `icon` and `color`, and in `text` what a screen reader says. A `ToggleColumn` or `SelectColumn` has the raw value in `state`. A `ViewColumn` has `html`: its Jinja view gets `record` (the attributes and what `with(..)` loaded), `state` and its `viewData`.

### View

What a page's screen draws:

```json
{
  "type": "page", "kind": "EditRecord", "title": "Edit Department", "heading": "Edit Department", "subheading": null,
  "breadcrumbs": [{ "label": "Departments", "url": "/acme/app/departments" }, { "label": "Edit", "url": null }],
  "headerActions": [Action], "headerWidgets": [Node], "headerWidgetsColumns": 2, "footerWidgets": [Node],
  "tabs": { "active": "all", "items": [{ "key": "all", "label": "All", "badge": null, "badgeColor": null, "icon": null }] },
  "content": [Node], "formActions": [Action], "stickyFormActions": false, "submit": "save",
  "relationManagers": { "active": "0", "items": [{ "key": "0", "label": "Products", "badge": null, "icon": null }], "content": [Node] },
  "subNavigation": [{ "label": "Settings", "icon": null, "url": "…", "active": true }], "maxContentWidth": null, "html": null, "embedded": [Node], "modals": [Modal]
}
```

`html` is the page's own view, `Page::view()`. The browser shows it in place of `content` and `formActions`, as in Filament, but the form is still there to fill, check and save. `embedded` has the screens inside it (`Page::embedded_screens()`), each drawn into the element that has its key in `data-embedded`.

`subNavigation` has the record's own pages: `Resource::record_sub_navigation()` names their routes, and each page's `navigation()` has the label and icon. They stand as tabs under the heading.

A widget's view has `"type": "widget"` and its `kind`: `stats` with `Stats`, `chart` with `Chart`, a `table`, or `html`.

### Shell

What surrounds every page. It comes with each GET and never changes by itself:

```json
{
  "id": "app", "url": "/acme/app", "brand": { "name": "…", "logo": "…", "logoHeight": "…", "favicon": "…" },
  "css": ":root { --primary-500: …; }", "head": "<html of the render hooks>",
  "navigation": [{ "label": "Master Data", "icon": null, "collapsible": true, "items": [
    { "label": "Departments", "icon": "heroicon-o-building-office-2", "url": "…", "active": true, "badge": null, "badgeColor": null, "badgeTooltip": null, "children": [] }
  ] }],
  "user": { "name": "…", "email": "…", "avatar": "…", "menu": [Action] },
  "scripts": ["/js/app/preview-bridge.js"],
  "hooks": { "topbarEnd": "<html>", "sidebarNavStart": "<html>" },
  "notificationsUrl": "…", "spa": true, "unsavedChangesAlerts": true
}
```

`hooks` has the panel's render hooks by their Filament names in camel case, drawn from their Jinja views. `scripts` are the panel's own (`->assets([Js::make(..)])`), run once the page is drawn. They find a small `window.Livewire`: `hook('commit', ..)` with `respond`, `succeed` and `fail`, and the `livewire:init` event.

Notifications that come with a redirect show on the page it loads, as Filament keeps them in the session.

HTML that the server draws (a `View`, a `ViewField`, a `Placeholder`) keeps its Alpine state when it changes: the next HTML is morphed into the page as Livewire does, by `wire:key` or `id`. `extra_input_attributes(..)` may hold Alpine's `x-on:input`, and values that a script types into a field reach the state.

## Icons

An icon is its Blade name: `heroicon-o-trash`, `heroicon-m-trash`, `heroicon-s-trash`, `heroicon-c-trash`. The browser draws it from the SVG files of `point-filament/vendor/blade-ui-kit/blade-heroicons`, with the classes that Filament gives it.

## Proving it

- Behaviour that Filament defines (state, validation, table queries, formatting) is proven against PHP: a scenario runs the same definition in both, or a test holds output that PHP printed. Say in the test where the expected text comes from.
- Markup is proven by comparing it with the HTML that the PHP app serves for the same screen.
