/** The fields that Filament draws with its own JavaScript, mounted inside React. */
import { useMemo } from 'react';
import type { ComponentNode, Option } from '../types';
import { cn } from '../ui/cn';
import { InputWrapper } from '../ui/layout';
import { actionList } from '../actions';
import { dayjsFormat } from './dates';
import { fieldId } from './FieldWrapper';
import { useField } from './useField';

/** A value as JavaScript source. */
const js = (value: unknown) => JSON.stringify(value ?? null).replace(/</g, '\\u003c');

const source = (name: string) => `/js/filament/forms/components/${name}.js`;

function alpine(component: string, data: string): Record<string, string> {
    return { 'x-load': '', 'x-load-src': source(component), 'x-data': data };
}

/**
 * The component's methods on the server, which Filament's own scripts call as
 * `$callSchemaComponentMethod(name, arguments)` or by name: see the magics in `runtime/alpine.ts`.
 */
const schemaMethods = (methods: Record<string, string>) => ({
    'data-schema-methods': `({ ${Object.entries(methods)
        .map(([name, body]) => `${name}: ${body}`)
        .join(', ')} })`,
});

/** Alpine reads `x-data` once, so what the server changes needs a new element. */
const identity = (value: unknown) => js(value);

const jsOptions = (options: Option[]): unknown[] =>
    options.map(([value, label]) =>
        Array.isArray(label)
            ? { label: value, options: jsOptions(label) }
            : { label, value: String(value), isDisabled: false },
    );

export function JsSelect({ node }: { node: ComponentNode }) {
    const props = node.props ?? {};
    const field = useField(node);
    const key = js(node.key);
    const options = jsOptions(node.options ?? []);
    const labels = (node.selectedLabels ?? []).map(([value, label]) => ({ label, value: String(value) }));
    const dynamic = node.options === undefined;
    const call = (method: string, args = '') => `$wire.callSchemaComponentMethod(${key}, ${js(method)}, [${args}])`;
    const pairs = 'r => (r ?? []).map(o => Array.isArray(o) ? { value: String(o[0]), label: o[1] } : o)';
    const settings = {
        canOptionLabelsWrap: true,
        canSelectPlaceholder: props.selectablePlaceholder !== false,
        hasDynamicOptions: false,
        hasDynamicSearchResults: dynamic,
        hasInitialNoOptionsMessage: true,
        id: fieldId(node),
        initialOptionLabel: props.multiple ? null : (labels[0]?.label ?? null),
        initialOptionLabels: props.multiple ? labels : [],
        initialState: field.value,
        isAutofocused: Boolean(props.autofocus),
        isDisabled: Boolean(node.disabled),
        isHtmlAllowed: false,
        isMultiple: Boolean(props.multiple),
        isReorderable: false,
        // Every dropdown can be searched, whatever the screen asked for.
        isSearchable: true,
        livewireId: 'screen',
        loadingMessage: 'Loading...',
        maxItems: props.maxItems ?? null,
        maxItemsMessage: `Only ${props.maxItems ?? ''} can be selected.`,
        noOptionsMessage: props.noOptionsMessage ?? 'No options available.',
        noSearchResultsMessage: props.noSearchResultsMessage ?? 'No options match your search.',
        options,
        optionsLimit: props.optionsLimit ?? 50,
        placeholder: props.placeholder ?? 'Select an option',
        position: null,
        searchDebounce: 1000,
        searchingMessage: props.searchingMessage ?? 'Searching...',
        searchPrompt: props.searchPrompt ?? 'Start typing to search...',
        searchableOptionFields: ['label'],
        statePath: field.path,
    };
    const data = `selectFormComponent({
        ...${js(settings)},
        state: $wire.$entangle(${js(field.path)}, ${props.live === 'change'}),
    })`;
    const methods = schemaMethods({
        getOptionLabel: `async () => (await ${call('getOptionLabels')})?.[0]?.[1] ?? null`,
        getOptionLabelsForJs: `async () => (${pairs})(await ${call('getOptionLabels')})`,
        getOptionsForJs: `async () => ${js(options)}`,
        getSearchResultsForJs: `async ({ search }) => (${pairs})(await ${call('getSearchResults', 'search')})`,
    });

    return (
        <InputWrapper
            disabled={node.disabled}
            invalid={field.invalid}
            prefix={props.prefix}
            prefixIcon={props.prefixIcon}
            suffix={props.suffix}
            suffixIcon={props.suffixIcon}
            prefixActions={actionList(node.actions?.prefix, 'iconButton')}
            suffixActions={actionList(node.actions?.suffix, 'iconButton')}
            className="fi-fo-select"
        >
            <div className="fi-hidden" x-data="{ isDisabled: false }" />
            <div
                key={identity([options, node.disabled, labels])}
                className="fi-select-input"
                {...alpine('select', data)}
                {...methods}
                {...(props.extraAlpineAttributes as object)}
                dangerouslySetInnerHTML={{ __html: '<div x-ref="select"></div>' }}
            />
        </InputWrapper>
    );
}

const attribute = (value: string) => value.replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');

function pickerHtml(node: ComponentNode): string {
    const props = node.props ?? {};
    const hasDate = node.type !== 'TimePicker';
    const hasTime = node.type !== 'DatePicker';
    const guard = 'if (! $el.disabled) ';
    const keys = [
        ['arrow-left', 'focusPreviousDay()'],
        ['arrow-right', 'focusNextDay()'],
        ['arrow-up', 'focusPreviousWeek()'],
        ['arrow-down', 'focusNextWeek()'],
        ['backspace', 'clearState()'],
        ['clear', 'clearState()'],
        ['delete', 'clearState()'],
    ]
        .map(([key, action]) => `x-on:keydown.${key}.prevent.stop="${guard}${action}"`)
        .join(' ');
    const time = (model: string, label: string, max: number) =>
        `<input max="${max}" min="0" step="1" type="number" inputmode="numeric" aria-label="${label}" x-on:blur="checkTimeInputValidity" x-on:invalid="timeInputInvalid" x-model.debounce="${model}" />`;
    const separator = '<span class="fi-fo-date-time-picker-time-input-separator">:</span>';
    const calendar = `<div class="fi-fo-date-time-picker-panel-header">
<select aria-label="Month" x-model="focusedMonth" class="fi-fo-date-time-picker-month-select"><template x-for="(month, index) in months"><option x-bind:value="index" x-text="month"></option></template></select>
<input type="number" inputmode="numeric" aria-label="Year" x-model.debounce="focusedYear" class="fi-fo-date-time-picker-year-input" />
</div>
<div class="fi-fo-date-time-picker-calendar-header"><template x-for="(day, index) in dayLabels" x-bind:key="index"><div x-text="day" class="fi-fo-date-time-picker-calendar-header-day"></div></template></div>
<div role="grid" class="fi-fo-date-time-picker-calendar"><template x-for="day in emptyDaysInFocusedMonth" x-bind:key="day"><div></div></template><template x-for="day in daysInFocusedMonth" x-bind:key="day"><div x-text="day" x-on:click="dayIsDisabled(day) || selectDate(day)" x-on:mouseenter="setFocusedDay(day)" role="option" x-bind:aria-selected="focusedDate.date() === day" x-bind:class="{ 'fi-fo-date-time-picker-calendar-day-today': dayIsToday(day), 'fi-focused': focusedDate.date() === day, 'fi-selected': dayIsSelected(day), 'fi-disabled': dayIsDisabled(day), }" class="fi-fo-date-time-picker-calendar-day"></div></template></div>`;
    const clock = `<div class="fi-fo-date-time-picker-time-inputs">${time('hour', 'Hour', 23)}${separator}${time('minute', 'Minute', 59)}${
        props.seconds === false ? '' : separator + time('second', 'Second', 59)
    }</div>`;

    return `<input x-ref="maxDate" type="hidden" value="${attribute(props.maxDate ?? '')}" />
<input x-ref="minDate" type="hidden" value="${attribute(props.minDate ?? '')}" />
<input x-ref="disabledDates" type="hidden" value="[]" />
<button x-ref="button" x-on:click="togglePanelVisibility()" x-on:keydown.enter.prevent.stop="if (! $el.disabled) { isOpen() ? selectDate() : togglePanelVisibility() }" ${keys} aria-label="${attribute(props.placeholder ?? '')}" type="button" tabindex="-1" ${node.disabled ? 'disabled' : ''} class="fi-fo-date-time-picker-trigger">
<input ${node.disabled ? 'disabled' : ''} readonly placeholder="${attribute(props.placeholder ?? '')}" x-model="displayText" id="${attribute(fieldId(node))}" class="fi-fo-date-time-picker-display-text-input" />
</button>
<div x-ref="panel" x-cloak x-float.placement.bottom-start.offset.flip.shift="{ offset: 8 }" class="fi-fo-date-time-picker-panel">${hasDate ? calendar : ''}${hasTime ? clock : ''}</div>`;
}

export function DateTimePicker({ node }: { node: ComponentNode }) {
    const props = node.props ?? {};
    const field = useField(node);
    const fallback =
        node.type === 'DatePicker'
            ? 'M j, Y'
            : node.type === 'TimePicker'
              ? `H:i${props.seconds === false ? '' : ':s'}`
              : `M j, Y H:i${props.seconds === false ? '' : ':s'}`;
    const data = `dateTimePickerFormComponent({
        defaultFocusedDate: null,
        displayFormat: ${js(dayjsFormat(props.displayFormat ?? fallback))},
        firstDayOfWeek: 1,
        isAutofocused: ${Boolean(props.autofocus)},
        locale: 'en',
        shouldCloseOnDateSelection: ${Boolean(props.closeOnDateSelection)},
        state: $wire.$entangle(${js(field.path)}, ${props.live === 'change'}),
    })`;
    const html = pickerHtml(node);

    return (
        <InputWrapper disabled={node.disabled} invalid={field.invalid} className="fi-fo-date-time-picker">
            <div
                key={identity([html, data])}
                {...alpine('date-time-picker', data)}
                dangerouslySetInnerHTML={{ __html: html }}
            />
        </InputWrapper>
    );
}

export function ColorPicker({ node }: { node: ComponentNode }) {
    const props = node.props ?? {};
    const field = useField(node);
    const id = attribute(fieldId(node));
    const data = `colorPickerFormComponent({
        isAutofocused: ${Boolean(props.autofocus)},
        isDisabled: ${Boolean(node.disabled)},
        isLive: ${props.live !== undefined},
        isLiveDebounced: ${typeof props.live === 'number'},
        isLiveOnBlur: ${props.live === 'blur'},
        liveDebounce: ${typeof props.live === 'number' ? props.live : 'null'},
        state: $wire.$entangle(${js(field.path)}),
    })`;
    const html = `<input x-on:focus="$refs.panel.open($refs.input)" x-on:keydown.enter.prevent.stop="togglePanelVisibility()" x-ref="input" aria-controls="${id}-panel" autocomplete="off" id="${id}" type="text" x-model="state" class="fi-input" ${node.disabled ? 'disabled' : ''} />
<div aria-hidden="true" class="fi-fo-color-picker-preview my-auto me-3 size-5 shrink-0 rounded-full select-none" x-on:click="togglePanelVisibility()" x-bind:class="{ 'fi-empty': ! state, }" x-bind:style="{ 'background-color': state }"></div>
<div x-cloak x-float.placement.bottom-start.offset.flip.shift="{ offset: 8 }" x-ref="panel" id="${id}-panel" role="dialog" aria-label="Color picker" class="fi-fo-color-picker-panel"><hex-color-picker x-ref="picker" color=""></hex-color-picker></div>`;

    return (
        <InputWrapper disabled={node.disabled} invalid={field.invalid} className="fi-fo-color-picker">
            <div
                key={identity([html, data])}
                className="fi-input-wrp-content"
                {...alpine('color-picker', data)}
                dangerouslySetInnerHTML={{ __html: html }}
            />
        </InputWrapper>
    );
}

export function FileUpload({ node }: { node: ComponentNode }) {
    const props = node.props ?? {};
    const field = useField(node);
    const key = js(node.key);
    const path = js(field.path);
    const call = (method: string, args: string) => `$wire.callSchemaComponentMethod(${key}, ${js(method)}, [${args}])`;
    const settings = {
        acceptedFileTypes: props.acceptedFileTypes ?? (props.image ? ['image/*'] : null),
        canEditSvgs: true,
        hasCircleCropper: false,
        hasImageEditor: false,
        imageEditorMode: 1,
        isAvatar: false,
        isDeletable: props.deletable !== false,
        isDisabled: Boolean(node.disabled),
        isDownloadable: false,
        isMultiple: Boolean(props.multiple),
        isOpenable: false,
        isPasteable: true,
        isPreviewable: true,
        isReorderable: Boolean(props.reorderable),
        loadingIndicatorPosition: 'right',
        locale: 'en',
        maxSize: props.maxSize ? `${props.maxSize}KB` : null,
        mimeTypeMap: [],
        panelLayout: 'compact',
        // `null` is FilePond's own text.
        placeholder: props.placeholder ?? null,
        removeUploadedFileButtonPosition: 'left',
        shouldOrientImageFromExif: true,
        uploadButtonPosition: 'right',
        uploadingMessage: 'Uploading file...',
        uploadProgressIndicatorPosition: 'right',
    };
    const data = useMemo(
        () => `fileUploadFormComponent({
        ...${js(settings)},
        state: $wire.$entangle(${path}),
        statePath: ${path},
    })`,
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [JSON.stringify(settings), key, path],
    );
    const methods = schemaMethods({
        deleteUploadedFile: `async ({ fileKey }) => ${call('removeUploadedFile', 'fileKey')}`,
        removeUploadedFile: `async ({ fileKey }) => ${call('removeUploadedFile', 'fileKey')}`,
        reorderUploadedFiles: 'async () => {}',
        getUploadedFiles: `async () => {
                        const files = {};
                        for (const [fileKey, value] of Object.entries($wire.$get(${path}) ?? {})) {
                            if (! String(value).startsWith('livewire-file:')) files[fileKey] = await ${call('loadStateFile', 'fileKey')};
                        }
                        return files;
                    }`,
    });
    const id = attribute(fieldId(node));
    const html = `<div class="fi-fo-file-upload-input-ctn"><input x-ref="input" aria-labelledby="${id}-label" type="file" ${node.disabled ? 'disabled' : ''} /></div>
<div x-show="error" x-text="error" x-cloak role="alert" class="fi-fo-file-upload-error-message"></div>`;

    return (
        <div
            key={identity(data)}
            id={fieldId(node)}
            role="group"
            className={cn('fi-fo-file-upload', `fi-align-${props.alignment ?? 'start'}`)}
            {...alpine('file-upload', data)}
            {...methods}
            dangerouslySetInnerHTML={{ __html: html }}
        />
    );
}
