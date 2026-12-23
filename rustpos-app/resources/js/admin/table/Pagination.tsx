/** `filament/support`'s pagination. */
import type { Pagination as Pages } from '../types';
import { Button } from '../ui/Button';
import { cn } from '../ui/cn';
import { Icon } from '../ui/Icon';
import { InputWrapper } from '../ui/layout';

const format = (value: number) => value.toLocaleString('en-US');

/** The page numbers that Laravel's paginator offers with `onEachSide(0)`; `null` is a gap. */
export function pageNumbers(current: number, last: number): (number | null)[] {
    const range = (from: number, to: number) => Array.from({ length: to - from + 1 }, (_, index) => from + index);
    if (last < 8) return range(1, last);
    if (current <= 4) return [...range(1, 4), null, last - 1, last];
    if (current > last - 4) return [1, 2, null, ...range(last - 3, last)];
    return [1, 2, null, current, null, last - 1, last];
}

function Item({
    label,
    aria,
    icon,
    active,
    disabled,
    onClick,
}: {
    label?: string;
    aria?: string;
    icon?: string;
    active?: boolean;
    disabled?: boolean;
    onClick?: () => void;
}) {
    return (
        <li className={cn('fi-pagination-item', { 'fi-active': active, 'fi-disabled': disabled })}>
            <button
                type="button"
                className="fi-pagination-item-btn"
                aria-label={aria}
                disabled={disabled}
                onClick={onClick}
            >
                {icon && <Icon name={icon} />}
                {label && <span className="fi-pagination-item-label">{label}</span>}
            </button>
        </li>
    );
}

export function Pagination({
    pages,
    go,
    perPage,
}: {
    pages: Pages;
    go: (page: number) => void;
    perPage: (value: number | 'all') => void;
}) {
    const { page, total, lastPage } = pages;
    const size = pages.perPage === 'all' ? total : pages.perPage;
    const first = total === 0 ? 0 : (page - 1) * size + 1;
    const last = Math.min(page * size, total);
    const select = (
        <select
            className="fi-select-input"
            value={pages.perPage}
            onChange={(event) => perPage(event.target.value === 'all' ? 'all' : Number(event.target.value))}
        >
            {pages.options.map((option) => (
                <option key={option} value={option}>
                    {option === 'all' ? 'All' : option}
                </option>
            ))}
        </select>
    );

    return (
        <nav aria-label="Pagination navigation" className="fi-pagination">
            {page > 1 && (
                <Button
                    className="fi-pagination-previous-btn"
                    color="gray"
                    label="Previous"
                    onClick={() => go(page - 1)}
                />
            )}
            <span className="fi-pagination-overview">
                {total === 1
                    ? 'Showing 1 result'
                    : `Showing ${format(first)} to ${format(last)} of ${format(total)} results`}
            </span>
            {pages.options.length > 1 && (
                <div className="fi-pagination-records-per-page-select-ctn">
                    <label className="fi-pagination-records-per-page-select fi-compact">
                        <InputWrapper>{select}</InputWrapper>
                        <span className="fi-sr-only">Per page</span>
                    </label>
                    <label className="fi-pagination-records-per-page-select">
                        <InputWrapper prefix="Per page">{select}</InputWrapper>
                    </label>
                </div>
            )}
            {page < lastPage && (
                <Button className="fi-pagination-next-btn" color="gray" label="Next" onClick={() => go(page + 1)} />
            )}
            {lastPage > 1 && (
                <ol className="fi-pagination-items">
                    {page > 1 && pages.extremeLinks && (
                        <Item aria="First" icon="heroicon-m-chevron-double-left" onClick={() => go(1)} />
                    )}
                    {page > 1 && <Item aria="Previous" icon="heroicon-m-chevron-left" onClick={() => go(page - 1)} />}
                    {pageNumbers(page, lastPage).map((number, index) =>
                        number === null ? (
                            <Item key={`gap${index}`} label="..." disabled />
                        ) : (
                            <Item
                                key={number}
                                label={format(number)}
                                aria={`Go to page ${format(number)}`}
                                active={number === page}
                                onClick={() => go(number)}
                            />
                        ),
                    )}
                    {page < lastPage && (
                        <Item aria="Next" icon="heroicon-m-chevron-right" onClick={() => go(page + 1)} />
                    )}
                    {page < lastPage && pages.extremeLinks && (
                        <Item aria="Last" icon="heroicon-m-chevron-double-right" onClick={() => go(lastPage)} />
                    )}
                </ol>
            )}
        </nav>
    );
}
