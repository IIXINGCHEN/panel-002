import { injectDialogRootContext } from 'reka-ui';
import { haptic } from '@/native/bridge';

// Dragging a phone's bottom sheet closed by the handle at its top (data-slot="sheet-grab"), the way
// a phone's own sheets close. For the content of a dialog or a side panel.
export function useDragToClose() {
    const dialog = injectDialogRootContext(null);

    let sheet: HTMLElement | null = null;
    let startY = 0;
    let startedAt = 0;
    let dragged = 0;

    function grab(event: TouchEvent): void {
        sheet = (event.currentTarget as HTMLElement).closest<HTMLElement>(
            "[role='dialog']",
        );
        if (!sheet) return;

        startY = event.touches[0].clientY;
        startedAt = performance.now();
        dragged = 0;
        sheet.style.transition = 'none';
    }

    function drag(event: TouchEvent): void {
        if (!sheet) return;

        dragged = Math.max(0, event.touches[0].clientY - startY);
        sheet.style.transform = `translateY(${dragged}px)`;
    }

    function release(): void {
        const el = sheet;
        sheet = null;
        if (!el) return;

        // Far enough, or a quick flick down: it goes. Otherwise it springs back.
        const speed = dragged / Math.max(1, performance.now() - startedAt);
        if (dialog && (dragged > 120 || (dragged > 40 && speed > 0.5))) {
            haptic('light');
            el.style.transition = 'transform 200ms cubic-bezier(0.4, 0, 1, 1)';
            el.style.transform = 'translateY(100%)';
            window.setTimeout(() => {
                // It's already off screen, so the usual closing animation would only jump it back.
                el.style.animation = 'none';
                dialog.onOpenChange(false);
                window.setTimeout(() => {
                    el.style.removeProperty('animation');
                    el.style.removeProperty('transform');
                    el.style.removeProperty('transition');
                }, 400);
            }, 190);

            return;
        }

        el.style.transition = 'transform 280ms cubic-bezier(0.32, 0.72, 0, 1)';
        el.style.transform = '';
    }

    return { grab, drag, release };
}
