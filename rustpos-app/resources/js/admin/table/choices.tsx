import type { ReactNode } from 'react';
import type { Option } from '../types';

export const choices = (options: Option[]): ReactNode =>
    options.map(([value, label]) =>
        Array.isArray(label) ? (
            <optgroup key={value} label={String(value)}>
                {choices(label)}
            </optgroup>
        ) : (
            <option key={value} value={value}>
                {label}
            </option>
        ),
    );
