import { onBeforeUnmount, watch } from 'vue';
import type { Ref } from 'vue';

// On a phone, how much of the window the on-screen keyboard covers, as --keyboard-inset on <html>,
// with the height still visible as --visual-height. iOS doesn't shrink the page for the keyboard,
// so a sheet pinned to the bottom would otherwise sit behind it, under the field you're typing in.
export function useKeyboardInset(enabled: Readonly<Ref<boolean>>): void {
    function update(): void {
        const view = window.visualViewport;
        if (!view) {
            return;
        }

        const covered = Math.max(
            0,
            window.innerHeight - view.height - view.offsetTop,
        );
        const root = document.documentElement.style;
        root.setProperty('--keyboard-inset', `${Math.round(covered)}px`);
        root.setProperty('--visual-height', `${Math.round(view.height)}px`);
    }

    function start(): void {
        window.visualViewport?.addEventListener('resize', update);
        window.visualViewport?.addEventListener('scroll', update);
        update();
    }

    function stop(): void {
        window.visualViewport?.removeEventListener('resize', update);
        window.visualViewport?.removeEventListener('scroll', update);
        document.documentElement.style.removeProperty('--keyboard-inset');
        document.documentElement.style.removeProperty('--visual-height');
    }

    watch(enabled, (on) => (on ? start() : stop()), { immediate: true });
    onBeforeUnmount(stop);
}
