export type ClassValue = string | false | null | undefined | Record<string, unknown>;

/** Blade's `@class`: strings, and keys whose value holds. */
export function cn(...values: ClassValue[]): string | undefined {
    const names: string[] = [];
    for (const value of values) {
        if (!value) continue;
        if (typeof value === 'string') names.push(value);
        else for (const [name, on] of Object.entries(value)) if (on) names.push(name);
    }
    return names.join(' ') || undefined;
}
