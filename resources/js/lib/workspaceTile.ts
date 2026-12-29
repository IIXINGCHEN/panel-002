const tileColors = [
    'bg-[#1B2A45] text-[#93BBFD]',
    'bg-[#3A2A0C] text-[#FBBF24]',
    'bg-[#14322A] text-[#6EE7B7]',
    'bg-[#3B1A2A] text-[#F9A8D4]',
    'bg-[#2A2346] text-[#C4B5FD]',
];

export function workspaceTileColor(id: number): string {
    return tileColors[id % tileColors.length] ?? '';
}

export function workspaceInitial(name: string): string {
    return name.trim().charAt(0).toUpperCase() || '?';
}

/** Drawn in public/images/avatars. The things come first; robots are what people pick for themselves. */
const ICONS = [
    'floppy',
    'terminal',
    'server',
    'browser',
    'chip',
    'antennae',
    'headphones',
    'helmet',
    'shades',
    'beacon',
    'horns',
    'earmuffs',
    'beanie',
    'propeller',
    'cap',
];
const THINGS = 5;

/**
 * The icon each of someone's workspaces gets. It goes by id, and when two would match the newer one
 * takes the next free icon, so workspaces in a list look different and keep theirs as more are added.
 */
export function workspaceIcons(ids: number[]): Map<number, string> {
    const icons = new Map<number, string>();
    const taken = new Set<string>();

    for (const id of [...new Set(ids)].sort((a, b) => a - b)) {
        const things = ICONS.slice(0, THINGS);
        const start = id % THINGS;
        const order = [
            ...things.slice(start),
            ...things.slice(0, start),
            ...ICONS.slice(THINGS),
        ];
        const icon =
            order.find((name) => !taken.has(name)) ?? ICONS[id % ICONS.length];
        icons.set(id, icon);
        taken.add(icon);
    }

    return icons;
}
