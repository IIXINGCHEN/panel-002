export type IconTone = 'dark' | 'light';

/**
 * Whether an icon disappears on a background of its own shade: 'dark' for a
 * dark drawing with nothing behind it, 'light' for a light one, null when it
 * can be seen on both. Takes RGBA pixels, as canvas gives them.
 */
export function iconTone(pixels: ArrayLike<number>): IconTone | null {
    const total = pixels.length / 4;
    let shown = 0;
    let light = 0;
    for (let i = 0; i < pixels.length; i += 4) {
        const alpha = pixels[i + 3] / 255;
        shown += alpha;
        light +=
            alpha *
            (0.2126 * linear(pixels[i]) +
                0.7152 * linear(pixels[i + 1]) +
                0.0722 * linear(pixels[i + 2]));
    }
    // A filled square brings its own background.
    if (shown === 0 || shown > total * 0.95) return null;
    const luminance = light / shown;

    return luminance < 0.08 ? 'dark' : luminance > 0.75 ? 'light' : null;
}

function linear(channel: number): number {
    return (channel / 255) ** 2.2;
}
