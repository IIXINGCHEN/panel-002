export function localInput(date: Date): string {
    const pad = (n: number) => String(n).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

export function tomorrowEarly(): string {
    const date = new Date();
    date.setDate(date.getDate() + 1);
    date.setHours(4, 0, 0, 0);

    return localInput(date);
}
