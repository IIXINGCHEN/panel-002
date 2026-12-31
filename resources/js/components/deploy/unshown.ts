/** The errors nothing on screen says: their field is folded away, or was never drawn. */
export function unshown(
    errors: Record<string, string>,
    shown: string,
): string[] {
    const flat = (text: string) => text.replace(/\s+/g, ' ').trim();
    const page = flat(shown);

    return [...new Set(Object.values(errors))].filter(
        (message) => flat(message) !== '' && !page.includes(flat(message)),
    );
}
