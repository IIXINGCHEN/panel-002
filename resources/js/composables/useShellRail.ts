import { ref } from 'vue';
import type { Ref } from 'vue';

const KEY = 'workspace-rail-hidden';

function stored(): boolean {
    try {
        return window.localStorage.getItem(KEY) === '1';
    } catch {
        return false;
    }
}

const hidden = ref(typeof window === 'undefined' ? false : stored());

/** Whether the new dashboard's side rail is hidden, on this device. */
export function useShellRail(): {
    hidden: Ref<boolean>;
    toggle: () => void;
} {
    function toggle(): void {
        hidden.value = !hidden.value;

        try {
            window.localStorage.setItem(KEY, hidden.value ? '1' : '0');
        } catch {}
    }

    return { hidden, toggle };
}
