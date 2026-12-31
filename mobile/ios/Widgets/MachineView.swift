import SwiftUI
import WidgetKit

/// One machine. The number someone picked is the big one.
struct MachineView: View {
    let machine: Feed.Machine
    let metric: Metric
    let at: Date
    let family: WidgetFamily

    @Environment(\.palette) private var palette

    private var value: Int? { metric.of(machine) }

    var body: some View {
        switch family {
        case .accessoryCircular: circle
        case .accessoryRectangular: strip
        case .accessoryInline: Text(line)
        case .systemMedium: medium
        default: small
        }
    }

    // MARK: Home screen

    private var small: some View {
        VStack(alignment: .leading, spacing: 0) {
            name
            Spacer(minLength: 4)
            if machine.state == .online || value != nil {
                Figure(value: value.map(String.init) ?? "–", unit: value == nil ? "" : "%", size: 44)
                Text(metric.name)
                    .font(.widget(13))
                    .foregroundStyle(palette.muted)
                    .padding(.bottom, 10)
                Blocks(percent: value ?? 0, count: 14, height: 10)
            } else {
                gone(size: 28)
            }
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .leading)
    }

    private var medium: some View {
        VStack(alignment: .leading, spacing: 0) {
            HStack {
                name
                Spacer(minLength: 8)
                Updated(at: at)
            }
            Spacer(minLength: 6)
            if machine.state == .online {
                HStack(alignment: .top, spacing: 18) {
                    ForEach(Metric.allCases, id: \.self) { each in
                        VStack(alignment: .leading, spacing: 5) {
                            Figure(value: each.of(machine).map(String.init) ?? "–", unit: each.of(machine) == nil ? "" : "%", size: 26)
                            Blocks(percent: each.of(machine) ?? 0, count: 11, height: 7)
                            Text(each.name)
                                .font(.widget(12))
                                .foregroundStyle(palette.muted)
                        }
                    }
                }
                Spacer(minLength: 8)
                Bars(points: metric.history(machine), top: 100) { palette.load($0) }
                    .frame(height: 30)
                    .accessibilityLabel("\(metric.name) over the last 6 hours")
            } else {
                gone(size: 34)
            }
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .leading)
    }

    private var name: some View {
        HStack(spacing: 7) {
            Dot(colour: machine.state == .online ? palette.good : machine.state == .offline ? palette.bad : palette.busy)
            Text(machine.name)
                .font(.widgetStrong(14))
                .lineLimit(1)
        }
        .accessibilityLabel("\(machine.name), \(machine.state.rawValue)")
    }

    private func gone(size: CGFloat) -> some View {
        VStack(alignment: .leading, spacing: 2) {
            Figure(value: machine.state == .connecting ? "Connecting" : "Offline", size: size)
                .foregroundStyle(machine.state == .connecting ? palette.text : palette.bad)
            if let seen = machine.seenAt {
                Text("Last heard from \(ago(seen, now: .now)) ago")
                    .font(.widget(12))
                    .foregroundStyle(palette.muted)
            }
        }
    }

    // MARK: Lock screen

    private var line: String {
        machine.state == .online ? "\(machine.name) \(metric.name) \(value.map { "\($0)%" } ?? "–")" : "\(machine.name) is \(machine.state.rawValue)"
    }

    private var circle: some View {
        Gauge(value: Double(value ?? 0), in: 0 ... 100) {
            Text(metric == .memory ? "Mem" : metric.name)
        } currentValueLabel: {
            Text(value.map(String.init) ?? "–")
        }
        .gaugeStyle(.accessoryCircular)
        .privacySensitive()
        .accessibilityLabel(line)
    }

    private var strip: some View {
        VStack(alignment: .leading, spacing: 3) {
            Text(machine.name)
                .font(.headline)
                .widgetAccentable()
                .lineLimit(1)
            if machine.state == .online {
                Text("\(metric.name) \(value.map { "\($0)%" } ?? "–")")
                Blocks(percent: value ?? 0, count: 16, height: 7)
            } else {
                Text(machine.state == .offline ? "Offline" : "Connecting")
                if let seen = machine.seenAt {
                    Text("Heard from \(ago(seen)) ago").opacity(0.7)
                }
            }
        }
        .frame(maxWidth: .infinity, alignment: .leading)
        .privacySensitive()
    }
}
