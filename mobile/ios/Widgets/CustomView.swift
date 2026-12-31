import SwiftUI
import WidgetKit

/// The widget someone puts together themselves: the numbers they picked, in their order.
struct CustomView: View {
    let feed: Feed
    let tiles: [Tile]
    let name: String?
    let at: Date
    let family: WidgetFamily

    @Environment(\.palette) private var palette

    var body: some View {
        let shown = Array(tiles.prefix(CustomSettings.room(family))).map { Shown($0, feed) }
        let columns = family == .systemSmall ? 1 : 2
        let rows = stride(from: 0, to: shown.count, by: columns).map { Array(shown[$0 ..< min($0 + columns, shown.count)]) }
        let title = name?.trimmingCharacters(in: .whitespaces) ?? ""

        VStack(alignment: .leading, spacing: 0) {
            if !title.isEmpty || family == .systemLarge {
                HStack {
                    Text(title)
                        .font(.widgetStrong(14))
                        .lineLimit(1)
                    Spacer(minLength: 8)
                    if family != .systemSmall {
                        Updated(at: at)
                    }
                }
                .padding(.bottom, 8)
            }
            VStack(spacing: 0) {
                ForEach(Array(rows.enumerated()), id: \.offset) { index, row in
                    if index > 0 {
                        Spacer(minLength: 6)
                    }
                    HStack(alignment: .top, spacing: 20) {
                        ForEach(row) { tile in
                            cell(tile, tight: !title.isEmpty && family != .systemLarge)
                        }
                        if row.count < columns {
                            Color.clear.frame(maxWidth: .infinity, maxHeight: 1)
                        }
                    }
                }
            }
            .frame(maxHeight: .infinity)
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
    }

    private func cell(_ tile: Shown, tight: Bool) -> some View {
        Link(destination: Open.page(tile.path)) {
            VStack(alignment: .leading, spacing: tight ? 2 : 4) {
                Text(tile.label)
                    .font(.widget(12))
                    .foregroundStyle(palette.muted)
                    .lineLimit(1)
                Figure(value: tile.value, unit: tile.unit, size: tight ? 21 : 25)
                    .foregroundStyle(tile.wrong ? palette.bad : palette.text)
                if let percent = tile.percent {
                    Blocks(percent: percent, count: 14, height: 7)
                } else {
                    Text(tile.detail)
                        .font(.widget(12))
                        .foregroundStyle(palette.muted)
                        .lineLimit(1)
                        .frame(height: 7)
                }
            }
            .frame(maxWidth: .infinity, alignment: .leading)
        }
        .accessibilityElement(children: .combine)
    }
}

/// A tile with its number filled in.
private struct Shown: Identifiable {
    let id: String
    var label = ""
    var value = "–"
    var unit = ""
    var percent: Int?
    var detail = ""
    var wrong = false
    var path = "/"

    init(_ tile: Tile, _ feed: Feed) {
        id = tile.id
        switch tile {
        case let .machine(id, metric):
            guard let machine = feed.machines.first(where: { $0.id == id }) else {
                label = "Removed"
                return
            }
            label = "\(machine.name) \(metric.name)"
            path = machine.path
            if machine.state == .offline {
                value = "Offline"
                detail = machine.seenAt.map { "For \(ago($0))" } ?? ""
                wrong = true
            } else if let number = metric.of(machine) {
                value = "\(number)"
                unit = "%"
                percent = number
            }
        case let .monitor(id):
            guard let monitor = feed.monitors.first(where: { $0.id == id }) else {
                label = "Removed"
                return
            }
            label = monitor.name
            path = monitor.path
            detail = monitor.uptime.map { "\(uptimeText($0)) up" } ?? ""
            switch monitor.state {
            case .up:
                value = monitor.ms.map(String.init) ?? "Up"
                unit = monitor.ms == nil ? "" : "ms"
            case .down:
                value = "Down"
                detail = monitor.since.map { "For \(ago($0))" } ?? ""
                wrong = true
            case .paused: value = "Paused"
            case .waiting: value = "Waiting"
            }
        case let .workspace(slug, fact):
            guard let workspace = feed.workspaces.first(where: { $0.id == slug }) else {
                label = "Removed"
                return
            }
            label = fact.name
            path = workspace.path
            fill(fact, workspace)
        }
    }

    private mutating func fill(_ fact: Fact, _ workspace: Feed.Workspace) {
        switch fact {
        case .machines:
            let machines = workspace.machines
            value = "\(machines.online)/\(machines.total)"
            detail = machines.online == machines.total ? "All online" : "\(machines.total - machines.online) offline"
        case .problems:
            value = "\(workspace.problems.count)"
            detail = workspace.problems.list.first?.title ?? "Nothing wrong"
            wrong = workspace.problems.critical > 0
        case .monitors:
            let monitors = workspace.monitors
            value = "\(monitors.total - monitors.down)/\(monitors.total)"
            detail = monitors.down == 0 ? "All up" : "\(monitors.down) down"
            wrong = monitors.down > 0
            path = workspace.path + "/monitors"
        case .uptime:
            value = workspace.uptime.map { $0.formatted(.number.precision(.fractionLength(0 ... 2))) } ?? "–"
            unit = workspace.uptime == nil ? "" : "%"
            detail = "This month"
            path = workspace.path + "/monitors"
        case .deploy:
            guard let deploy = workspace.deploys.first else {
                detail = "Nothing yet"
                return
            }
            let state = DeployState(deploy)
            value = state.word
            detail = deploy.at.map { "\(deploy.name), \(ago($0))" } ?? deploy.name
            wrong = state == .failed
            path = deploy.path
        }
    }
}
