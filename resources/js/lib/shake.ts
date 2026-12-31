export function shake(field: HTMLElement | null | undefined): void {
    if (!field) return;
    field.classList.remove('so-shake');
    field.getBoundingClientRect(); // lays the page out again, so the shake can replay
    field.classList.add('so-shake');
    field.focus();
}
