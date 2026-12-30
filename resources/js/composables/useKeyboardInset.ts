import { onBeforeUnmount, watch } from 'vue';
import type { Ref } from 'vue';

// On a phone, how much of the window the on-screen keyboard covers, as --keyboard-inset on <html>,
// with the part still visible as --visual-top and --visual-height, and data-keyboard while it's up.
// Safari doesn't shrink the page for the keyboard but scrolls all of it up, so a sheet as tall as the
// screen would lose its top. In our own app, and on Android, the page itself gets shorter.
export function useKeyboardInset(enabled: Readonly<Ref<boolean>>): void {
    // The tallest the page has been at this width: how tall it is without a keyboard.
    let tallest = 0;
    let width = 0;

    function update(): void {
        const view = window.visualViewport;
        if (!view) {
            return;
        }

        const root = document.documentElement;
        // Not innerHeight: on an iPhone that's only the part above the keyboard.
        const page = root.clientHeight;
        if (root.clientWidth !== width) {
            width = root.clientWidth;
            tallest = 0;
        }
        tallest = Math.max(tallest, page);

        const covered = Math.max(0, page - view.height - view.offsetTop);
        root.style.setProperty('--keyboard-inset', `${Math.round(covered)}px`);
        root.style.setProperty(
            '--visual-top',
            `${Math.round(view.offsetTop)}px`,
        );
        root.style.setProperty(
            '--visual-height',
            `${Math.round(view.height)}px`,
        );
        // More than a browser's own bars take, so it's the keyboard.
        root.toggleAttribute('data-keyboard', tallest - view.height > 150);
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
        document.documentElement.style.removeProperty('--visual-top');
        document.documentElement.style.removeProperty('--visual-height');
        document.documentElement.removeAttribute('data-keyboard');
    }

    watch(enabled, (on) => (on ? start() : stop()), { immediate: true });
    onBeforeUnmount(stop);
}
