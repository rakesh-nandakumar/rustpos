/** Filament's `OneTimeCodeInput`: a box for each digit, as its `one-time-code.js` fills them. */
import { type ChangeEvent, type KeyboardEvent, type PointerEvent, useRef, useState } from 'react';

interface Props {
    id?: string;
    length?: number;
    value: string;
    onChange: (value: string) => void;
    autoFocus?: boolean;
    disabled?: boolean;
    required?: boolean;
}

export function OneTimeCode({ id, length = 6, value, onChange, autoFocus, disabled, required }: Props) {
    const group = useRef<HTMLDivElement>(null);
    const spread = (text: string) => Array.from({ length }, (_, index) => text.replace(/\D/g, '')[index] ?? '');
    // The boxes themselves, since one in the middle may be empty.
    const [boxes, setBoxes] = useState(() => spread(value));
    if (boxes.join('') !== value && spread(value).join('') !== boxes.join('')) setBoxes(spread(value));

    const firstEmpty = (digits: string[]) => (digits.includes('') ? digits.indexOf('') : length - 1);
    const focus = (index: number) => {
        const box = group.current?.querySelectorAll('input')[Math.max(0, Math.min(index, length - 1))];
        box?.focus();
        box?.setSelectionRange(0, 1);
    };
    const commit = (digits: string[]) => {
        setBoxes(digits);
        onChange(digits.join(''));
    };
    const type = (index: number, event: ChangeEvent<HTMLInputElement>) => {
        const typed = event.target.value;
        // More than one character was pasted or filled in by the browser.
        if (typed.length > 1) {
            const digits = spread(typed);
            commit(digits);
            focus(firstEmpty(digits));
        } else if (!/\D/.test(typed)) {
            commit(boxes.with(index, typed));
            if (typed) focus(index + 1);
        }
    };
    const press = (index: number, event: KeyboardEvent<HTMLInputElement>) => {
        const erases = ['Backspace', 'Delete'].includes(event.key) && !boxes[index];
        if (erases || event.key === 'ArrowLeft') focus(index - 1);
        if (event.key === 'ArrowRight') focus(index + 1);
        if (erases || event.key === 'ArrowLeft' || event.key === 'ArrowRight') event.preventDefault();
    };
    /** An empty box isn't focused ahead of the next one to fill. */
    const point = (index: number, event: PointerEvent) => {
        const first = Math.min(index, firstEmpty(boxes));
        if (first === index) return;
        event.preventDefault();
        focus(first);
    };

    return (
        <div>
            <div ref={group} role="group" className="fi-one-time-code-input-ctn">
                {boxes.map((digit, index) => (
                    <input
                        key={index}
                        className="fi-one-time-code-input-digit"
                        type="text"
                        inputMode="numeric"
                        autoComplete={index === 0 ? 'one-time-code' : 'off'}
                        aria-label={index === 0 ? undefined : `Character ${index + 1} of ${length}`}
                        id={index === 0 ? id : undefined}
                        autoFocus={index === 0 && autoFocus}
                        disabled={disabled}
                        required={index === 0 && required}
                        value={digit}
                        onChange={(event) => type(index, event)}
                        onKeyDown={(event) => press(index, event)}
                        onFocus={(event) => event.target.setSelectionRange(0, 1)}
                        onPointerDown={(event) => point(index, event)}
                    />
                ))}
            </div>
        </div>
    );
}
