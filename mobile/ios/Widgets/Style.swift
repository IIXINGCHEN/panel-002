import SwiftUI
import WidgetKit

/// The dashboard's colours (app.css), for the look someone chose.
struct Palette {
    var page: Color
    var text: Color
    var muted: Color
    var lit: Color
    var unlit: Color
    var good: Color
    var busy: Color
    var bad: Color

    static let dark = Palette(
        page: Color(hex: 0x0B0B18), text: Color(hex: 0xF7F8FE), muted: Color(hex: 0x9DA1BC), lit: Color(hex: 0xA3B0E5),
        unlit: Color(hex: 0x23253A), good: Color(hex: 0x3EC46D), busy: Color(hex: 0xF5A833), bad: Color(hex: 0xF0695A)
    )
    static let light = Palette(
        page: .white, text: Color(hex: 0x090915), muted: Color(hex: 0x63667C), lit: Color(hex: 0x4C5EE6),
        unlit: Color(hex: 0xDFE3F5), good: Color(hex: 0x1E9E4C), busy: Color(hex: 0xE8950F), bad: Color(hex: 0xDC4A3A)
    )
    static let blue = Palette(
        page: Color(hex: 0x4C5EE6), text: .white, muted: Color(hex: 0xDDE2FB), lit: .white,
        unlit: Color(hex: 0x6F7EEC), good: Color(hex: 0xA6F0BF), busy: Color(hex: 0xFFD18A), bad: Color(hex: 0xFFC2BA)
    )
    /// Tinted and clear home screens, and the lock screen: iOS picks the colour, so only how solid each
    /// part is counts.
    static let plain = Palette(
        page: .clear, text: .white, muted: .white.opacity(0.65), lit: .white,
        unlit: .white.opacity(0.22), good: .white, busy: .white, bad: .white
    )

    static func of(_ look: Look, _ scheme: ColorScheme) -> Palette {
        switch look {
        case .automatic: return scheme == .dark ? dark : light
        case .light: return light
        case .dark: return dark
        case .blue: return blue
        }
    }

    /// As the dashboard has it: blue until it runs high.
    func load(_ percent: Int) -> Color {
        percent >= 80 ? bad : percent >= 60 ? busy : lit
    }
}

private struct PaletteKey: EnvironmentKey {
    static let defaultValue = Palette.dark
}

extension EnvironmentValues {
    var palette: Palette {
        get { self[PaletteKey.self] }
        set { self[PaletteKey.self] = newValue }
    }
}

extension View {
    /// Spline Sans pulls a space in after a 1, so "web-1 CPU" reads as one word at this size. Setting any
    /// kerning of our own turns the font's off.
    func evenlySpaced() -> some View {
        kerning(0.01)
    }
}

/// A widget in its colours: the look someone chose, or iOS's own on a tinted home screen.
struct Dressed<Content: View>: View {
    let look: Look
    @ViewBuilder var content: Content

    @Environment(\.colorScheme) private var scheme
    @Environment(\.widgetRenderingMode) private var mode

    var body: some View {
        let palette = mode == .fullColor ? Palette.of(look, scheme) : .plain

        content
            .environment(\.palette, palette)
            .foregroundStyle(palette.text)
            .evenlySpaced()
            .containerBackground(for: .widget) { palette.page }
    }
}

/// The dashboard's meter: a row of blocks.
struct Blocks: View {
    let percent: Int
    var count = 12
    var height: CGFloat = 8

    @Environment(\.palette) private var palette

    var body: some View {
        let lit = percent <= 0 ? 0 : max(1, Int((Double(min(100, percent)) / 100 * Double(count)).rounded()))

        HStack(spacing: 2) {
            ForEach(0 ..< count, id: \.self) { n in
                Rectangle()
                    .fill(n < lit ? palette.load(percent) : palette.unlit)
                    .widgetAccentable(n < lit)
            }
        }
        .frame(height: height)
        .accessibilityHidden(true)
    }
}

/// The hours before now, as bars. Times with nothing recorded stay empty.
struct Bars: View {
    let points: [Int?]
    /// The top of the graph; its own highest point when there's none.
    var top: Int?
    var colour: ((Int) -> Color)?

    @Environment(\.palette) private var palette

    var body: some View {
        let highest = max(1, top ?? (points.compactMap { $0 }.max() ?? 1))

        GeometryReader { box in
            HStack(alignment: .bottom, spacing: 2) {
                ForEach(Array(points.enumerated()), id: \.offset) { index, point in
                    Rectangle()
                        .fill(point.map { colour?($0) ?? palette.lit } ?? palette.unlit)
                        // The newest ones stand out.
                        .opacity(point == nil || index >= points.count - 4 ? 1 : 0.6)
                        .frame(height: point.map { max(3, box.size.height * CGFloat(min($0, highest)) / CGFloat(highest)) } ?? 2)
                        .widgetAccentable(point != nil)
                }
            }
            .frame(maxHeight: .infinity, alignment: .bottom)
        }
        .accessibilityHidden(true)
    }
}

struct Dot: View {
    let colour: Color

    var body: some View {
        Circle()
            .fill(colour)
            .frame(width: 7, height: 7)
            .accessibilityHidden(true)
    }
}

/// A big number with its unit a little smaller beside it.
struct Figure: View {
    let value: String
    var unit = ""
    var size: CGFloat

    var body: some View {
        HStack(alignment: .firstTextBaseline, spacing: size * 0.04) {
            Text(value)
                .font(.custom("ServerOS-Heading", fixedSize: size))
                .tracking(-size * 0.03)
            if !unit.isEmpty {
                Text(unit)
                    .font(.custom("ServerOS-Heading", fixedSize: size * 0.56))
            }
        }
        .lineLimit(1)
        .minimumScaleFactor(0.6)
        .contentTransition(.numericText())
    }
}

/// When these numbers are from. Pressing it reads them again.
struct Updated: View {
    let at: Date

    @Environment(\.palette) private var palette

    var body: some View {
        Button(intent: Refresh()) {
            HStack(spacing: 4) {
                Text(at, style: .time)
                Image(systemName: "arrow.clockwise")
                    .font(.system(size: 9, weight: .bold))
            }
            .font(.widget(12))
            .foregroundStyle(palette.muted)
            .contentShape(Rectangle())
        }
        .buttonStyle(.plain)
        .accessibilityLabel("Refresh")
    }
}

extension Font {
    /// Widgets don't grow with the phone's text size: there's nowhere for them to grow to.
    static func widget(_ size: CGFloat) -> Font {
        .custom("ServerOS-Text", fixedSize: size)
    }

    static func widgetStrong(_ size: CGFloat) -> Font {
        .custom("ServerOS-Strong", fixedSize: size)
    }
}

/// "3h", "2d": how long ago, short enough for a row.
func ago(_ date: Date, now: Date = .now) -> String {
    let minutes = max(0, Int(now.timeIntervalSince(date) / 60))
    switch minutes {
    case 0: return "now"
    case ..<60: return "\(minutes)m"
    case ..<1440: return "\(minutes / 60)h"
    default: return "\(minutes / 1440)d"
    }
}

/// Up as people say it: 100%, 99.98%.
func uptimeText(_ uptime: Double) -> String {
    uptime.formatted(.number.precision(.fractionLength(0 ... 2))) + "%"
}
