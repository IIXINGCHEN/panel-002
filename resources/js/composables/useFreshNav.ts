import { ref } from 'vue';

// Sidebar rows marked new keep their "New" badge until the person first opens them, on this device.
const KEY = 'nav-seen';

function read(): string[] {
    try {
        const parsed: unknown = JSON.parse(
            window.localStorage.getItem(KEY) ?? '[]',
        );

        return Array.isArray(parsed)
            ? parsed.filter((v): v is string => typeof v === 'string')
            : [];
    } catch {
        return [];
    }
}

const seen = ref<string[]>(typeof window === 'undefined' ? [] : read());

export function useFreshNav(): {
    isFresh: (key: string) => boolean;
    markSeen: (key: string) => void;
} {
    return {
        isFresh: (key) => !seen.value.includes(key),
        markSeen: (key) => {
            if (seen.value.includes(key)) return;
            seen.value = [...seen.value, key];
            try {
                window.localStorage.setItem(KEY, JSON.stringify(seen.value));
            } catch {
                // Private mode: the badge just comes back next time.
            }
        },
    };
}
