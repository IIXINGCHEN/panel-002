import SwiftUI
import WebKit

/// Whether the page runs behind the clock and the home indicator, and the colours at its top and
/// bottom. Only the dashboard's phone layout leaves room for them (html.mobile-ui, with
/// viewport-fit=cover); every other page, such as signing in, starts below the clock, and the
/// strips take the page's own colours.
struct PageEdges: Equatable {
    var full = false
    /// Whether it's a ServerOS page at all, rather than whatever else is at the address someone typed.
    var panel = true
    var top = Brand.ink
    var bottom = Brand.ink
    /// What can be read on the colour at the top.
    var topText = Color.white

    static let name = "edges"

    /// Runs in the app's own script world, so the page can't see it or send anything as it.
    static let script = """
    (() => {
        const handler = window.webkit.messageHandlers.\(name);
        const dark = matchMedia('(prefers-color-scheme: dark)');
        let last = '';

        // Painted onto one pixel, so any way of writing a colour comes out as red, green, blue, alpha.
        const canvas = document.createElement('canvas');
        canvas.width = canvas.height = 1;
        const pen = canvas.getContext('2d', { willReadFrequently: true });
        const read = (style) => {
            pen.clearRect(0, 0, 1, 1);
            pen.fillStyle = 'transparent';
            pen.fillStyle = style;
            pen.fillRect(0, 0, 1, 1);
            return [...pen.getImageData(0, 0, 1, 1).data];
        };

        // The first solid colour at the page's left edge at that height, clear of cards and buttons.
        const colour = (y) => {
            for (let at = document.elementFromPoint(1, y); at; at = at.parentElement) {
                const [red, green, blue, alpha] = read(getComputedStyle(at).backgroundColor);
                if (alpha === 255) return [red, green, blue];
            }
            return dark.matches ? [9, 9, 21] : [255, 255, 255];
        };

        const look = () => {
            const cover = document.querySelector('meta[name=viewport]')?.content.includes('viewport-fit=cover');
            const full = !!cover && document.documentElement.classList.contains('mobile-ui');
            const panel = !!document.querySelector('[data-page]');
            const next = JSON.stringify({ full, panel, top: colour(1), bottom: colour(innerHeight - 2) });
            if (next !== last) handler.postMessage(last = next);
        };

        // Once the page has settled: straight away, and again after its own transitions.
        let waiting;
        const soon = () => {
            requestAnimationFrame(look);
            clearTimeout(waiting);
            waiting = setTimeout(look, 350);
        };

        new MutationObserver(soon).observe(document.documentElement, { attributes: true, attributeFilter: ['class', 'style'] });
        document.addEventListener('inertia:navigate', soon);
        document.addEventListener('inertia:finish', soon);
        addEventListener('load', soon);
        addEventListener('resize', soon);
        dark.addEventListener('change', soon);
        soon();
    })();
    """

    init() {}

    init?(message: String) {
        struct Report: Decodable {
            let full: Bool
            let panel: Bool
            let top: [Double]
            let bottom: [Double]
        }

        guard let report = try? JSONDecoder().decode(Report.self, from: Data(message.utf8)),
              report.top.count == 3, report.bottom.count == 3
        else {
            return nil
        }

        func colour(_ parts: [Double]) -> Color {
            Color(.sRGB, red: parts[0] / 255, green: parts[1] / 255, blue: parts[2] / 255)
        }
        full = report.full
        panel = report.panel
        top = colour(report.top)
        bottom = colour(report.bottom)
        let light = 0.299 * report.top[0] + 0.587 * report.top[1] + 0.114 * report.top[2]
        topText = light > 150 ? Brand.ink : .white
    }
}
