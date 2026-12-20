/**
 * Whether reloading the page now would throw away something the user typed.
 * The restarting screen doesn't reload by itself when it would. It errs on the
 * side of keeping the page: the worst case is one click on "Reload".
 *
 * Nothing here needs a browser, so it can be tried in node.
 */

/** As much of a form field as this looks at. */
type Field = {
    tagName?: string;
    type?: string;
    value?: string;
    textContent?: string | null;
    isConnected?: boolean;
    isContentEditable?: boolean;
};

const NOT_TYPED_IN = ['button', 'submit', 'reset', 'image', 'hidden'];

function isField(target: unknown): target is Field {
    if (typeof target !== 'object' || target === null) return false;
    const { tagName, type, isContentEditable } = target as Field;
    if (isContentEditable === true) return true;
    if (tagName === 'TEXTAREA' || tagName === 'SELECT') return true;

    return tagName === 'INPUT' && !NOT_TYPED_IN.includes(type ?? 'text');
}

function holdsSomething(field: Field): boolean {
    if (field.type === 'checkbox' || field.type === 'radio') return true;

    return (field.isContentEditable ? field.textContent : field.value) !== '';
}

export type UnsavedInput = {
    /** The user changed this: an input, change, paste or drop event's target. */
    edited(target: unknown): void;
    /** The app showed this path: the first one, or a visit. */
    showed(path: string): void;
    has(): boolean;
};

export function createUnsavedInput(): UnsavedInput {
    const fields = new Set<Field>();
    let path: string | null = null;
    // Typed since this page was opened, even into a field that has been
    // taken off the screen again (another tab of the same form).
    let typedHere = false;

    return {
        edited(target) {
            if (!isField(target)) return;
            typedHere = true;
            fields.add(target);
        },
        showed(next) {
            if (path !== null && next !== path) {
                typedHere = false;
                // Fields that went with their page aren't held on to.
                for (const field of fields) {
                    if (field.isConnected !== true) fields.delete(field);
                }
            }
            path = next;
        },
        has() {
            if (typedHere) return true;

            // A field that stays across pages, like a message being written
            // in a side panel.
            return [...fields].some(
                (field) => field.isConnected === true && holdsSomething(field),
            );
        },
    };
}

/**
 * Whether the page asks to be kept when it is left, the way the browser does
 * before a reload. A page with unsaved work that was never typed (a workflow
 * dragged around) says so with a `beforeunload` listener.
 */
export function asksBeforeUnload(target: EventTarget): boolean {
    return !target.dispatchEvent(
        new Event('beforeunload', { cancelable: true }),
    );
}
