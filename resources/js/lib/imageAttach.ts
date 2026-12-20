// Why files were not all attached to an Ask AI message: nothing in the drop was an image, the
// message is full, or an image could not be read. null when every image went in.
export type AttachNote = 'only-images' | 'limit' | 'unreadable' | null;

// Where attached images go. Asked again for every file, not captured once: reading an image takes
// a moment, and the message may be sent meanwhile, which swaps the list for a new empty one.
export type AttachTarget = { count: () => number; add: (src: string) => void };

// Adds the images among `files` to `target`, up to `max` in all, and skips the rest. `read`
// shrinks one image to what a model reads. Resolves to the note to show, the last one that applies.
export async function attachImages(
    files: Iterable<File>,
    target: AttachTarget,
    max: number,
    read: (file: File) => Promise<string>,
): Promise<AttachNote> {
    const dropped = Array.from(files);
    let note: AttachNote = null;

    if (dropped.length > 0 && !dropped.some((f) => f.type.startsWith('image/')))
        note = 'only-images';

    for (const file of dropped) {
        if (!file.type.startsWith('image/')) continue;
        if (target.count() >= max) {
            note = 'limit';
            break;
        }
        try {
            target.add(await read(file));
        } catch {
            note = 'unreadable';
        }
    }

    return note;
}
