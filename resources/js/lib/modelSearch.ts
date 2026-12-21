/** A list with this many models or more gets a search field. */
export const SEARCH_FROM = 8;

export type ModelGroup<T> = {
    label: string | null;
    /** What the search and a screen reader call the group, when its label says more ("Your OpenRouter key"). */
    name?: string;
    options: T[];
};

/** What a typed search is made of: its words, lowercase. */
export function searchWords(query: string): string[] {
    return query.toLowerCase().split(/\s+/).filter(Boolean);
}

/**
 * "gpt5" also finds "gpt-5": a dash, dot, underscore or space may sit between
 * the letters and the number of a word, from the start of a word in the text.
 * Nothing looser, or "o1" would find "ergo 1.0".
 */
function spaced(word: string): RegExp | null {
    if (!/^[a-z]+\d[a-z\d.]*$/.test(word)) return null;
    const pattern = word
        .replaceAll('.', '\\.')
        .replace(/([a-z])(?=\d)/, '$1[-_. ]?');

    return new RegExp(`(?<![a-z\\d])${pattern}`);
}

/**
 * Whether a model answers a search: every word has to be somewhere in the
 * texts (its name, its id, its provider), in any order and any case.
 */
export function matchesModel(words: string[], ...texts: string[]): boolean {
    const text = texts.join(' ').toLowerCase();

    return words.every(
        (word) => text.includes(word) || spaced(word)?.test(text),
    );
}

/**
 * The groups with only the models a search finds: a group that finds
 * none is gone. The group's name counts, so "openrouter qwen" works.
 * Options in a group with no label (like "Automatic") are matched on
 * their own.
 */
export function filterModelGroups<T extends { label: string; id?: string }>(
    groups: ModelGroup<T>[],
    query: string,
): ModelGroup<T>[] {
    const words = searchWords(query);
    if (words.length === 0) return groups;

    return groups
        .map((group) => ({
            ...group,
            options: group.options.filter((o) =>
                matchesModel(
                    words,
                    group.name ?? group.label ?? '',
                    o.label,
                    o.id ?? '',
                ),
            ),
        }))
        .filter((group) => group.options.length > 0);
}

/** Models across every group, for deciding whether a list needs a search. */
export function countModels<T>(groups: ModelGroup<T>[]): number {
    return groups.reduce((sum, group) => sum + group.options.length, 0);
}
