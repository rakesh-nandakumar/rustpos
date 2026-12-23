/** A PHP date format as the Day.js one that Filament's date picker takes. */
const TOKENS: Record<string, string> = {
    d: 'DD',
    D: 'ddd',
    j: 'D',
    l: 'dddd',
    F: 'MMMM',
    m: 'MM',
    M: 'MMM',
    n: 'M',
    y: 'YY',
    Y: 'YYYY',
    a: 'a',
    A: 'A',
    g: 'h',
    G: 'H',
    h: 'hh',
    H: 'HH',
    i: 'mm',
    s: 'ss',
};

export const dayjsFormat = (php: string): string => php.replace(/[\s\S]/g, (char) => TOKENS[char] ?? char);
