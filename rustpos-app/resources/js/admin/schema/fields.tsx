/** Form fields: `filament/forms`' views. */
import { str } from '../runtime/state';
import { type ChangeEvent, type InputHTMLAttributes, type KeyboardEvent, useState } from 'react';
import { actionList } from '../actions';
import type { ComponentNode, Json, Kind, Option } from '../types';
import { IconButton, Link } from '../ui/Button';
import { cn } from '../ui/cn';
import { colorClasses } from '../ui/colors';
import { Icon } from '../ui/Icon';
import { grid, InputWrapper } from '../ui/layout';
import { FieldWrapper, fieldId } from './FieldWrapper';
import { ColorPicker, DateTimePicker, FileUpload, JsSelect } from './pickers';
import { Repeater } from './Repeater';
import { text, useField } from './useField';
import { Placeholder, ViewHtml } from './entries';

interface FieldProps {
    node: ComponentNode;
    /** Set in a repeater's table, or a simple repeater: the label is only for screen readers. */
    bare?: boolean;
}

/** The options as `[value, label]` pairs, or groups of them. */
export function choices(node: ComponentNode): Option[] {
    if (node.options) return node.options;
    if (node.props?.boolean) {
        return [
            [1, 'Yes'],
            [0, 'No'],
        ];
    }
    return [];
}

const flat = (options: Option[]): [string | number, string][] =>
    options.flatMap((option) => (Array.isArray(option[1]) ? option[1] : [option as [string | number, string]]));

const same = (value: Json, option: string | number) =>
    value !== null && (typeof value === 'boolean' ? Number(value) === Number(option) : str(value) === String(option));

const describe = (node: ComponentNode, value: string | number): string | undefined => {
    const descriptions = node.props?.descriptions;
    if (!descriptions) return undefined;
    return Array.isArray(descriptions)
        ? descriptions.find(([key]) => String(key) === String(value))?.[1]
        : descriptions[String(value)];
};

/** The attributes and wrapper parts that an `<input>` and its affixes share. */
function affixes(node: ComponentNode) {
    const props = node.props ?? {};
    return {
        disabled: node.disabled,
        prefix: props.prefix,
        prefixIcon: props.prefixIcon,
        suffix: props.suffix,
        suffixIcon: props.suffixIcon,
        prefixActions: actionList(node.actions?.prefix, 'iconButton'),
        suffixActions: actionList(node.actions?.suffix, 'iconButton'),
    };
}

function TextInput({ node }: FieldProps) {
    const props = node.props ?? {};
    const field = useField(node);
    const [revealed, setRevealed] = useState(false);
    const id = fieldId(node);
    const type = props.password
        ? revealed
            ? 'text'
            : 'password'
        : props.email
          ? 'email'
          : props.numeric || props.integer
            ? 'number'
            : props.tel
              ? 'tel'
              : props.urlInput
                ? 'url'
                : (props.type ?? 'text');
    const inputMode = props.inputMode ?? (props.integer ? 'numeric' : props.numeric ? 'decimal' : undefined);
    const affix = affixes(node);
    if (props.password && props.revealable) {
        for (const shown of [false, true]) {
            affix.suffixActions.push(
                <span
                    key={String(shown)}
                    style={{ display: 'contents' }}
                    data-hidden={revealed === shown ? undefined : ''}
                >
                    <IconButton
                        className="fi-ac-icon-btn-action"
                        size="sm"
                        icon={shown ? 'heroicon-m-eye-slash' : 'heroicon-m-eye'}
                        label={shown ? 'Hide password' : 'Show password'}
                        onClick={() => setRevealed(!shown)}
                    />
                </span>,
            );
        }
    }

    return (
        <InputWrapper {...affix} invalid={field.invalid} className="fi-fo-text-input">
            <input
                {...(props.extraInputAttributes as InputHTMLAttributes<HTMLInputElement>)}
                className={cn('fi-input', props.password && props.revealable && 'fi-revealable')}
                id={id}
                type={type}
                inputMode={inputMode as InputHTMLAttributes<HTMLInputElement>['inputMode']}
                step={props.step ?? (props.integer ? 1 : props.numeric ? 'any' : undefined)}
                autoComplete={typeof props.autocomplete === 'string' ? props.autocomplete : 'off'}
                autoFocus={props.autofocus}
                placeholder={props.placeholder}
                maxLength={props.numeric || props.integer ? undefined : (props.maxLength ?? props.length)}
                minLength={props.numeric || props.integer ? undefined : (props.minLength ?? props.length)}
                min={props.numeric || props.integer ? props.minValue : undefined}
                max={props.numeric || props.integer ? props.maxValue : undefined}
                list={props.datalist ? `${id}-list` : undefined}
                required={node.required}
                disabled={node.disabled}
                readOnly={props.readOnly}
                value={text(field.value)}
                onChange={(event) => field.set(event.target.value)}
                onBlur={field.blur}
            />
            {props.datalist && (
                <datalist id={`${id}-list`}>
                    {props.datalist.map((option) => (
                        <option key={option} value={option} />
                    ))}
                </datalist>
            )}
        </InputWrapper>
    );
}

function Textarea({ node }: FieldProps) {
    const props = node.props ?? {};
    const field = useField(node);
    const rows = props.rows ?? 2;
    const height = `${1.5 * rows + 0.75}rem`;
    const resize = (area: HTMLTextAreaElement | null) => {
        if (!area || !props.autosize || !area.parentElement) return;
        area.style.height = 'auto';
        area.parentElement.style.height = `${area.scrollHeight}px`;
        area.style.height = '100%';
    };

    return (
        <InputWrapper
            disabled={node.disabled}
            invalid={field.invalid}
            className={cn('fi-fo-textarea', props.autosize && 'fi-autosizable')}
        >
            <div style={{ height }}>
                <textarea
                    ref={resize}
                    id={fieldId(node)}
                    autoComplete="off"
                    autoFocus={props.autofocus}
                    cols={undefined}
                    rows={rows}
                    placeholder={props.placeholder}
                    maxLength={props.maxLength}
                    minLength={props.minLength}
                    required={node.required}
                    disabled={node.disabled}
                    readOnly={props.readOnly}
                    value={text(field.value)}
                    onChange={(event) => field.set(event.target.value)}
                    onBlur={field.blur}
                />
            </div>
        </InputWrapper>
    );
}

function Checkbox({ node, bare }: FieldProps) {
    const field = useField(node);
    const input = (
        <input
            id={fieldId(node)}
            type="checkbox"
            className={cn('fi-checkbox-input', field.invalid ? 'fi-invalid' : 'fi-valid')}
            required={node.required}
            disabled={node.disabled}
            autoFocus={node.props?.autofocus}
            checked={Boolean(field.value)}
            onChange={(event) => field.set(event.target.checked)}
        />
    );
    if (bare) return input;
    const inline = node.props?.inline !== false;
    return (
        <FieldWrapper node={node} labelPrefix={inline ? input : undefined}>
            {inline ? undefined : input}
        </FieldWrapper>
    );
}

export function ToggleSwitch({
    on,
    onColor,
    offColor,
    onIcon,
    offIcon,
    disabled,
    id,
    label,
    onChange,
}: {
    on: boolean;
    onColor?: string | null;
    offColor?: string | null;
    onIcon?: string;
    offIcon?: string;
    disabled?: boolean;
    id?: string;
    label?: string;
    onChange: (on: boolean) => void;
}) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={on}
            aria-label={label}
            id={id}
            disabled={disabled}
            className={cn(
                'fi-fo-toggle fi-toggle',
                on ? 'fi-toggle-on' : 'fi-toggle-off',
                colorClasses('toggle', on ? (onColor ?? 'primary') : offColor),
            )}
            onClick={() => onChange(!on)}
        >
            <div>
                <div aria-hidden="true">{offIcon && <Icon name={offIcon} size="xs" />}</div>
                <div aria-hidden="true">{onIcon && <Icon name={onIcon} size="xs" />}</div>
            </div>
        </button>
    );
}

function Toggle({ node, bare }: FieldProps) {
    const props = node.props ?? {};
    const field = useField(node);
    const toggle = (
        <ToggleSwitch
            id={fieldId(node)}
            on={Boolean(field.value)}
            onColor={props.onColor}
            offColor={props.offColor}
            onIcon={props.onIcon}
            offIcon={props.offIcon}
            disabled={node.disabled}
            onChange={field.set}
        />
    );
    if (bare) return toggle;
    const inline = props.inline !== false;
    return (
        <FieldWrapper node={node} labelPrefix={inline ? toggle : undefined}>
            {inline ? undefined : toggle}
        </FieldWrapper>
    );
}

function Radio({ node }: FieldProps) {
    const props = node.props ?? {};
    const field = useField(node);
    const layout = grid(
        typeof props.columns === 'number' ? { default: props.columns } : (props.columns ?? { default: 1 }),
        false,
        true,
    );

    return (
        <div
            role="radiogroup"
            className={
                props.inline ? 'fi-fo-radio fi-inline' : cn(layout.className, 'fi-fo-radio fi-grid-direction-col')
            }
            style={props.inline ? undefined : layout.style}
        >
            {flat(choices(node)).map(([value, label]) => (
                <label key={value} className="fi-fo-radio-label">
                    <input
                        type="radio"
                        className={cn('fi-radio-input', field.invalid ? 'fi-invalid' : 'fi-valid')}
                        id={`${fieldId(node)}-${value}`}
                        name={node.key}
                        value={value}
                        required={node.required}
                        disabled={node.disabled}
                        checked={same(field.value, value)}
                        onChange={() => field.set(String(value))}
                    />
                    <div className="fi-fo-radio-label-text">
                        <p>{label}</p>
                        {describe(node, value) && (
                            <p className="fi-fo-radio-label-description">{describe(node, value)}</p>
                        )}
                    </div>
                </label>
            ))}
        </div>
    );
}

function CheckboxList({ node }: FieldProps) {
    const props = node.props ?? {};
    const field = useField(node);
    const [search, setSearch] = useState('');
    const options = flat(choices(node));
    const chosen = Array.isArray(field.value) ? field.value.map(String) : [];
    const shown = options.filter(([, label]) => label.toLowerCase().includes(search.toLowerCase()));
    const columns = props.columns ?? 1;
    const layout = grid(typeof columns === 'number' ? { default: 1, lg: columns } : columns, false, true);
    const choose = (values: string[]) => field.set(values);

    return (
        <div role="group" className="fi-fo-checkbox-list">
            {props.searchable && (
                <InputWrapper
                    className="fi-fo-checkbox-list-search-input-wrp"
                    prefixIcon="heroicon-m-magnifying-glass"
                    inlinePrefix
                >
                    <input
                        type="search"
                        className="fi-input fi-input-has-inline-prefix"
                        aria-label={props.searchPrompt ?? 'Start typing to search...'}
                        placeholder={props.searchPrompt ?? 'Start typing to search...'}
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                    />
                </InputWrapper>
            )}
            {props.bulkToggleable && !node.disabled && (
                <div className="fi-fo-checkbox-list-actions">
                    <span data-hidden={shown.every(([value]) => chosen.includes(String(value))) ? '' : undefined}>
                        <Link
                            className="fi-ac-link-action"
                            label="Select all"
                            size="sm"
                            color="primary"
                            onClick={() => choose([...new Set([...chosen, ...shown.map(([value]) => String(value))])])}
                        />
                    </span>
                    <span data-hidden={shown.some(([value]) => !chosen.includes(String(value))) ? '' : undefined}>
                        <Link
                            className="fi-ac-link-action"
                            label="Deselect all"
                            size="sm"
                            color="primary"
                            onClick={() =>
                                choose(chosen.filter((value) => !shown.some(([other]) => String(other) === value)))
                            }
                        />
                    </span>
                </div>
            )}
            <div
                className={cn(layout.className, 'fi-fo-checkbox-list-options fi-grid-direction-col')}
                style={layout.style}
            >
                {shown.map(([value, label]) => (
                    <div key={value} className="fi-fo-checkbox-list-option-ctn">
                        <label className="fi-fo-checkbox-list-option">
                            <input
                                type="checkbox"
                                className={cn('fi-checkbox-input', field.invalid ? 'fi-invalid' : 'fi-valid')}
                                value={value}
                                disabled={node.disabled}
                                checked={chosen.includes(String(value))}
                                onChange={(event) =>
                                    choose(
                                        event.target.checked
                                            ? [...chosen, String(value)]
                                            : chosen.filter((other) => other !== String(value)),
                                    )
                                }
                            />
                            <div className="fi-fo-checkbox-list-option-text">
                                <span className="fi-fo-checkbox-list-option-label">{label}</span>
                                {describe(node, value) && (
                                    <span className="fi-fo-checkbox-list-option-description">
                                        {describe(node, value)}
                                    </span>
                                )}
                            </div>
                        </label>
                    </div>
                ))}
            </div>
            {props.searchable && (
                <div
                    role="status"
                    aria-live="polite"
                    className="fi-fo-checkbox-list-no-search-results-message"
                    data-hidden={shown.length ? '' : undefined}
                >
                    {props.noSearchResultsMessage ?? 'No options match your search.'}
                </div>
            )}
        </div>
    );
}

function ToggleButtons({ node }: FieldProps) {
    const props = node.props ?? {};
    const field = useField(node);
    const options = flat(choices(node));
    const chosen = Array.isArray(field.value) ? field.value.map(String) : null;
    const colors = props.colors ?? (props.boolean ? { '1': 'success', '0': 'danger' } : {});

    const items = options.map(([value, label]) => {
        const id = `${fieldId(node)}-${value}`;
        const checked = props.multiple ? (chosen?.includes(String(value)) ?? false) : same(field.value, value);
        const color = colors[String(value)] ?? (typeof props.color === 'string' ? props.color : 'primary');
        const icon = props.icons?.[String(value)];
        const input = (
            <input
                type={props.multiple ? 'checkbox' : 'radio'}
                className="fi-fo-toggle-buttons-input"
                id={id}
                name={node.key}
                value={value}
                disabled={node.disabled}
                checked={checked}
                onChange={(event) =>
                    field.set(
                        props.multiple
                            ? event.target.checked
                                ? [...(chosen ?? []), String(value)]
                                : (chosen ?? []).filter((other) => other !== String(value))
                            : String(value),
                    )
                }
            />
        );
        // The colors are always there; the stylesheet shows them on the chosen button.
        const button = (
            <label
                htmlFor={id}
                className={cn('fi-btn fi-size-md', props.grouped && 'fi-btn-group-btn', colorClasses('button', color))}
            >
                {icon && <Icon name={icon} />}
                {label}
            </label>
        );
        return { value, input, button };
    });

    if (props.grouped) {
        return (
            <div role="radiogroup" className="fi-fo-toggle-buttons fi-btn-group">
                {items.flatMap((item) => [
                    <span key={`i${item.value}`} style={{ display: 'contents' }}>
                        {item.input}
                        {item.button}
                    </span>,
                ])}
            </div>
        );
    }
    const layout = grid(props.columns ?? { default: 1 }, false, true);
    return (
        <div
            role={props.multiple ? 'group' : 'radiogroup'}
            className={
                props.inline
                    ? 'fi-fo-toggle-buttons fi-inline'
                    : cn(layout.className, 'fi-fo-toggle-buttons fi-grid-direction-col')
            }
            style={props.inline ? undefined : layout.style}
        >
            {items.map((item) => (
                <div key={item.value} className="fi-fo-toggle-buttons-btn-ctn">
                    {item.input}
                    {item.button}
                </div>
            ))}
        </div>
    );
}

function NativeSelect({ node }: FieldProps) {
    const props = node.props ?? {};
    const field = useField(node);
    const option = ([value, label]: [string | number, string]) => (
        <option key={value} value={value}>
            {label}
        </option>
    );
    const value =
        field.value === null ? '' : typeof field.value === 'boolean' ? String(Number(field.value)) : text(field.value);

    return (
        <InputWrapper {...affixes(node)} invalid={field.invalid} className="fi-fo-select fi-fo-select-native">
            <select
                id={fieldId(node)}
                className="fi-select-input"
                autoFocus={props.autofocus}
                required={node.required}
                disabled={node.disabled}
                value={value}
                onChange={(event: ChangeEvent<HTMLSelectElement>) => field.set(event.target.value || null)}
                onBlur={field.blur}
            >
                {props.selectablePlaceholder !== false && (
                    <option value="">{props.placeholder ?? 'Select an option'}</option>
                )}
                {choices(node).map((entry) =>
                    Array.isArray(entry[1]) ? (
                        <optgroup key={entry[0]} label={String(entry[0])}>
                            {entry[1].map(option)}
                        </optgroup>
                    ) : (
                        option(entry as [string | number, string])
                    ),
                )}
            </select>
        </InputWrapper>
    );
}

/** Filament's own JavaScript draws a select that searches, takes several, or isn't native. */
const isNative = (node: ComponentNode) =>
    !node.props?.searchable && !node.props?.multiple && node.props?.native !== false;

function Select({ node }: FieldProps) {
    return isNative(node) ? <NativeSelect node={node} /> : <JsSelect node={node} />;
}

function TagsInput({ node }: FieldProps) {
    const props = node.props ?? {};
    const field = useField(node);
    const [draft, setDraft] = useState('');
    const tags = Array.isArray(field.value) ? field.value.map(String) : [];
    const id = fieldId(node);
    const add = () => {
        const tag = draft.trim();
        if (tag && !tags.includes(tag)) field.set([...tags, tag]);
        setDraft('');
    };
    const key = (event: KeyboardEvent) => {
        if (event.key === 'Enter' || event.key === ',') {
            event.preventDefault();
            add();
        } else if (event.key === 'Backspace' && draft === '') field.set(tags.slice(0, -1));
    };

    return (
        <InputWrapper {...affixes(node)} invalid={field.invalid} className="fi-fo-tags-input">
            <div>
                <input
                    autoComplete="off"
                    className="fi-input"
                    id={id}
                    type="text"
                    list={`${id}-suggestions`}
                    placeholder={props.placeholder ?? 'New tag'}
                    disabled={node.disabled}
                    value={draft}
                    onChange={(event) => setDraft(event.target.value)}
                    onKeyDown={key}
                    onBlur={add}
                />
                <div aria-live="polite" className="fi-sr-only" />
                <datalist id={`${id}-suggestions`}>
                    {(props.suggestions ?? [])
                        .filter((suggestion) => !tags.includes(suggestion))
                        .map((suggestion) => (
                            <option key={suggestion} value={suggestion} />
                        ))}
                </datalist>
                <div>
                    {tags.length > 0 && (
                        <div className="fi-fo-tags-input-tags-ctn">
                            {tags.map((tag) => (
                                <span key={tag} className={cn('fi-badge fi-size-md', colorClasses('badge', 'primary'))}>
                                    <span className="fi-badge-label-ctn">
                                        <span className="fi-badge-label">{tag}</span>
                                    </span>
                                    {!node.disabled && (
                                        <button
                                            type="button"
                                            className="fi-badge-delete-btn"
                                            aria-label={`Remove ${tag}`}
                                            onClick={() => field.set(tags.filter((other) => other !== tag))}
                                        >
                                            <Icon name="heroicon-m-x-mark" size="xs" />
                                        </button>
                                    )}
                                </span>
                            ))}
                        </div>
                    )}
                </div>
            </div>
        </InputWrapper>
    );
}

const PICKER_TYPES: Partial<Record<Kind, string>> = {
    DatePicker: 'date',
    DateTimePicker: 'datetime-local',
    TimePicker: 'time',
};

function DatePicker({ node }: FieldProps) {
    return node.props?.native === false ? <DateTimePicker node={node} /> : <NativeDate node={node} />;
}

function NativeDate({ node }: FieldProps) {
    const props = node.props ?? {};
    const field = useField(node);
    const type = PICKER_TYPES[node.type] ?? 'date';
    const raw = text(field.value);
    // The state is `Y-m-d H:i:s`; the input wants its own shape of it.
    const value =
        type === 'date'
            ? raw.slice(0, 10)
            : type === 'time'
              ? (raw.split(/[ T]/).pop() ?? '').slice(0, props.seconds === false ? 5 : 8)
              : raw.replace(' ', 'T').slice(0, props.seconds === false ? 16 : 19);

    return (
        <InputWrapper {...affixes(node)} invalid={field.invalid} className="fi-fo-date-time-picker">
            <input
                className="fi-input"
                id={fieldId(node)}
                type={type}
                autoFocus={props.autofocus}
                required={node.required}
                disabled={node.disabled}
                readOnly={props.readOnly}
                min={props.minDate}
                max={props.maxDate}
                step={type !== 'date' && props.seconds !== false ? 1 : undefined}
                value={value}
                onChange={(event) =>
                    field.set(
                        type === 'datetime-local' ? event.target.value.replace('T', ' ') : event.target.value || null,
                    )
                }
                onBlur={field.blur}
            />
        </InputWrapper>
    );
}

function OneTimeCodeInput({ node }: FieldProps) {
    const field = useField(node);
    const length = node.props?.length ?? 6;
    const value = text(field.value);
    const type = (index: number, character: string, element: HTMLInputElement) => {
        const digits = character.replace(/\D/g, '');
        const next = (value.slice(0, index) + digits + value.slice(index + Math.max(digits.length, 1))).slice(
            0,
            length,
        );
        field.set(next);
        const boxes = element.parentElement?.querySelectorAll('input');
        boxes?.[Math.min(digits ? index + digits.length : index, length - 1)]?.focus();
    };

    return (
        <div>
            <div role="group" className="fi-one-time-code-input-ctn">
                {Array.from({ length }, (_, index) => (
                    <input
                        key={index}
                        className="fi-one-time-code-input-digit"
                        type="text"
                        inputMode="numeric"
                        autoComplete={index === 0 ? 'one-time-code' : 'off'}
                        aria-label={index === 0 ? undefined : `Character ${index + 1} of ${length}`}
                        id={index === 0 ? fieldId(node) : undefined}
                        autoFocus={index === 0 && node.props?.autofocus}
                        disabled={node.disabled}
                        value={value[index] ?? ''}
                        onChange={(event) => type(index, event.target.value, event.target)}
                        onKeyDown={(event) => {
                            if (event.key === 'Backspace' && !value[index] && index > 0) {
                                event.currentTarget.parentElement?.querySelectorAll('input')[index - 1].focus();
                            }
                        }}
                    />
                ))}
            </div>
        </div>
    );
}

/** What stands in the field wrapper's content column, by kind. */
function control(node: ComponentNode) {
    switch (node.type) {
        case 'TextInput':
            return <TextInput node={node} />;
        case 'Textarea':
            return <Textarea node={node} />;
        case 'Radio':
            return <Radio node={node} />;
        case 'CheckboxList':
            return <CheckboxList node={node} />;
        case 'ToggleButtons':
            return <ToggleButtons node={node} />;
        case 'Select':
            return <Select node={node} />;
        case 'TagsInput':
            return <TagsInput node={node} />;
        case 'ColorPicker':
            return <ColorPicker node={node} />;
        case 'DatePicker':
        case 'DateTimePicker':
        case 'TimePicker':
            return <DatePicker node={node} />;
        case 'FileUpload':
            return <FileUpload node={node} />;
        case 'OneTimeCodeInput':
            return <OneTimeCodeInput node={node} />;
        case 'Repeater':
            return <Repeater node={node} />;
        default:
            return <ViewHtml html={node.html ?? ''} />;
    }
}

const WRAPPER_CLASSES: Partial<Record<Kind, string>> = {
    Textarea: 'fi-fo-textarea-wrp',
    Select: 'fi-fo-select-wrp',
    TagsInput: 'fi-fo-tags-input-wrp',
    ToggleButtons: 'fi-fo-toggle-buttons-wrp',
};

const GROUP_KINDS: Kind[] = ['Radio', 'CheckboxList', 'ToggleButtons', 'FileUpload', 'Repeater'];

export const fieldKinds = new Set<Kind>([
    'Checkbox',
    'CheckboxList',
    'ColorPicker',
    'DatePicker',
    'DateTimePicker',
    'FileUpload',
    'Hidden',
    'OneTimeCodeInput',
    'Placeholder',
    'Radio',
    'Repeater',
    'Select',
    'TagsInput',
    'Textarea',
    'TextInput',
    'TimePicker',
    'Toggle',
    'ToggleButtons',
    'ViewField',
]);

function Hidden({ node }: FieldProps) {
    const field = useField(node);
    return <input className="fi-fo-hidden" type="hidden" id={fieldId(node)} value={text(field.value)} readOnly />;
}

/** The control alone, for a cell of a repeater's table. */
export function Control({ node }: { node: ComponentNode }) {
    if (node.type === 'Checkbox') return <Checkbox node={node} bare />;
    if (node.type === 'Toggle') return <Toggle node={node} bare />;
    return control(node);
}

export function Field({ node }: { node: ComponentNode }) {
    if (node.type === 'Hidden') return <Hidden node={node} />;
    if (node.type === 'Placeholder') return <Placeholder node={node} />;
    if (node.type === 'Checkbox') return <Checkbox node={node} />;
    if (node.type === 'Toggle') return <Toggle node={node} />;

    return (
        <FieldWrapper
            node={node}
            className={WRAPPER_CLASSES[node.type]}
            labelTag={GROUP_KINDS.includes(node.type) ? 'div' : 'label'}
            tabIndex={node.type === 'ToggleButtons' ? -1 : undefined}
        >
            {control(node)}
        </FieldWrapper>
    );
}
