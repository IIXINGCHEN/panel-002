import SwiftUI
import WidgetKit

/// Whether one site is up, and how fast it has answered over the last day.
struct MonitorView: View {
    let monitor: Feed.Monitor
    let at: Date
    let family: WidgetFamily

    @Environment(\.palette) private var palette

    private var word: String {
        switch monitor.state {
        case .up: return "Up"
        case .down: return "Down"
        case .paused: return "Paused"
        case .waiting: return "Waiting"
        }
    }

    private var colour: Color {
        switch monitor.state {
        case .up: return palette.good
        case .down: return palette.bad
        default: return palette.busy
        }
    }

    var body: some View {
        switch family {
        case .accessoryInline:
            Text("\(monitor.name) \(word.lowercased())")
        case .accessoryRectangular:
            VStack(alignment: .leading, spacing: 3) {
                Text(monitor.name).font(.headline).widgetAccentable().lineLimit(1)
                Text(monitor.state == .up && monitor.ms != nil ? "Up, \(monitor.ms!) ms" : word)
                Bars(points: monitor.history).frame(height: 14)
            }
            .frame(maxWidth: .infinity, alignment: .leading)
            .privacySensitive()
        default:
            home
        }
    }

    private var home: some View {
        VStack(alignment: .leading, spacing: 0) {
            HStack(spacing: 7) {
                Dot(colour: colour)
                Text(monitor.name)
                    .font(.widgetStrong(14))
                    .lineLimit(1)
                if family != .systemSmall {
                    Spacer(minLength: 8)
                    Updated(at: at)
                }
            }
            Spacer(minLength: 4)
            if monitor.state == .up, let ms = monitor.ms {
                Figure(value: "\(ms)", unit: "ms", size: 40)
            } else {
                Figure(value: word, size: 34)
                    .foregroundStyle(monitor.state == .down ? palette.bad : palette.text)
            }
            Text(detail)
                .font(.widget(13))
                .foregroundStyle(palette.muted)
                .lineLimit(1)
                .minimumScaleFactor(0.85)
                .padding(.bottom, 8)
            Bars(points: monitor.history)
                .frame(height: family == .systemSmall ? 24 : 32)
                .accessibilityLabel("Response time over the last day")
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .leading)
    }

    private var detail: String {
        if monitor.state == .down {
            return monitor.since.map { "For \(ago($0))" } ?? "Not answering"
        }

        return monitor.uptime.map { "\(uptimeText($0)) up this month" } ?? word
    }
}
