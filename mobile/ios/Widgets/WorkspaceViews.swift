import SwiftUI
import WidgetKit

/// Murphy on how everything is: happy when nothing's wrong, reading the list when something is.
struct StatusView: View {
    let workspace: Feed.Workspace
    let at: Date
    let family: WidgetFamily

    @Environment(\.palette) private var palette

    private var problems: Feed.Workspace.Problems { workspace.problems }

    private var headline: String {
        problems.count == 0 ? "All good" : problems.count == 1 ? "1 problem" : "\(problems.count) problems"
    }

    private var counts: String {
        let machines = workspace.machines
        let online = machines.online == machines.total
            ? "\(machines.total) \(machines.total == 1 ? "machine" : "machines")"
            : "\(machines.online) of \(machines.total) machines up"
        guard workspace.monitors.total > 0 else {
            return online
        }
        let sites = workspace.monitors.down == 0
            ? "\(workspace.monitors.total) \(workspace.monitors.total == 1 ? "monitor" : "monitors")"
            : "\(workspace.monitors.down) \(workspace.monitors.down == 1 ? "monitor" : "monitors") down"

        return "\(online), \(sites)"
    }

    var body: some View {
        switch family {
        case .accessoryInline:
            Text("\(workspace.name): \(headline.lowercased())")
        case .accessoryRectangular:
            VStack(alignment: .leading, spacing: 2) {
                Text(headline).font(.headline).widgetAccentable()
                Text(problems.list.first?.title ?? counts).font(.caption).lineLimit(2)
            }
            .frame(maxWidth: .infinity, alignment: .leading)
            .privacySensitive()
        case .systemMedium: medium
        case .systemLarge: large
        default: small
        }
    }

    private var murphy: some View {
        MurphyPicture(problems.count == 0 ? .happy : .calm, look: CGPoint(x: 11, y: 5))
    }

    private var small: some View {
        VStack(alignment: .leading, spacing: 0) {
            murphy
                .frame(width: 70)
                .padding(.leading, -3)
            Spacer(minLength: 4)
            Figure(value: headline, size: 22)
            Text(problems.list.first?.title ?? counts)
                .font(.widget(12))
                .foregroundStyle(palette.muted)
                .lineLimit(2)
                .padding(.top, 2)
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .leading)
    }

    private var medium: some View {
        HStack(spacing: 16) {
            murphy
                .frame(width: 104)
            VStack(alignment: .leading, spacing: 0) {
                HStack {
                    Text(workspace.name)
                        .font(.widgetStrong(13))
                        .foregroundStyle(palette.muted)
                        .lineLimit(1)
                    Spacer(minLength: 8)
                    Updated(at: at)
                }
                Spacer(minLength: 4)
                Figure(value: headline, size: 28)
                if problems.count == 0 {
                    Text(counts)
                        .font(.widget(13))
                        .foregroundStyle(palette.muted)
                        .padding(.top, 3)
                    Spacer(minLength: 0)
                } else {
                    VStack(alignment: .leading, spacing: 6) {
                        ForEach(problems.list.prefix(2)) { problem in
                            ProblemRow(problem: problem)
                        }
                    }
                    .padding(.top, 8)
                }
            }
        }
        .frame(maxHeight: .infinity)
    }

    private var large: some View {
        VStack(alignment: .leading, spacing: 0) {
            HStack(spacing: 14) {
                murphy
                    .frame(width: 92)
                VStack(alignment: .leading, spacing: 2) {
                    HStack {
                        Text(workspace.name)
                            .font(.widgetStrong(13))
                            .foregroundStyle(palette.muted)
                            .lineLimit(1)
                        Spacer(minLength: 8)
                        Updated(at: at)
                    }
                    Figure(value: headline, size: 28)
                    Text(counts)
                        .font(.widget(13))
                        .foregroundStyle(palette.muted)
                        .lineLimit(1)
                        .minimumScaleFactor(0.85)
                }
            }
            // Rows share the height out between them, however many there are.
            let wrong = Array(problems.list.prefix(4))
            let machines = Array(workspace.busiest.prefix(8 - wrong.count))
            ForEach(wrong) { problem in
                Spacer(minLength: 6)
                ProblemRow(problem: problem)
            }
            if !wrong.isEmpty && !machines.isEmpty {
                Spacer(minLength: 6)
                Rectangle()
                    .fill(palette.unlit)
                    .frame(height: 0.5)
            }
            ForEach(machines) { machine in
                Spacer(minLength: 6)
                BusyRow(machine: machine)
            }
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .top)
    }
}

private struct ProblemRow: View {
    let problem: Feed.Workspace.Problem

    @Environment(\.palette) private var palette

    var body: some View {
        Link(destination: Open.page(problem.path)) {
            HStack(spacing: 8) {
                Dot(colour: problem.severity == "critical" ? palette.bad : palette.busy)
                Text(problem.title)
                    .font(.widget(13))
                    .lineLimit(1)
                Spacer(minLength: 4)
                if let since = problem.since {
                    Text(ago(since))
                        .font(.widget(12))
                        .foregroundStyle(palette.muted)
                }
            }
        }
    }
}

private struct BusyRow: View {
    let machine: Feed.Workspace.Busy

    @Environment(\.palette) private var palette

    var body: some View {
        Link(destination: Open.page(machine.path)) {
            HStack(spacing: 8) {
                Dot(colour: machine.state == .online ? palette.good : palette.bad)
                Text(machine.name)
                    .font(.widgetStrong(13))
                    .lineLimit(1)
                Spacer(minLength: 8)
                if let cpu = machine.cpu {
                    Blocks(percent: cpu, count: 12, height: 8)
                        .frame(width: 92)
                    Text("\(cpu)%")
                        .font(.widget(13))
                        .monospacedDigit()
                        .foregroundStyle(palette.muted)
                        .frame(width: 36, alignment: .trailing)
                } else {
                    Text(machine.state == .online ? "–" : machine.state.rawValue.capitalized)
                        .font(.widget(13))
                        .foregroundStyle(palette.muted)
                }
            }
        }
    }
}

/// The latest deploys, newest first.
struct DeploysView: View {
    let workspace: Feed.Workspace
    let at: Date
    let family: WidgetFamily

    @Environment(\.palette) private var palette

    var body: some View {
        VStack(alignment: .leading, spacing: 0) {
            HStack {
                Text("Deploys")
                    .font(.widgetStrong(14))
                Text(workspace.name)
                    .font(.widget(13))
                    .foregroundStyle(palette.muted)
                    .lineLimit(1)
                Spacer(minLength: 8)
                Updated(at: at)
            }
            Spacer(minLength: 8)
            if workspace.deploys.isEmpty {
                Text("Nothing deployed yet")
                    .font(.widget(13))
                    .foregroundStyle(palette.muted)
                Spacer(minLength: 0)
            } else {
                let rows = workspace.deploys.prefix(family == .systemLarge ? 6 : 3)
                ForEach(rows) { deploy in
                    row(deploy)
                    if deploy.id != rows.last?.id {
                        Spacer(minLength: 0)
                    }
                }
                if rows.count < (family == .systemLarge ? 6 : 3) {
                    Spacer(minLength: 0)
                        .layoutPriority(1)
                }
            }
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .topLeading)
    }

    private func row(_ deploy: Feed.Workspace.Deploy) -> some View {
        let state = DeployState(deploy)

        return Link(destination: Open.page(deploy.path)) {
            HStack(spacing: 8) {
                Dot(colour: state.colour(palette))
                VStack(alignment: .leading, spacing: 1) {
                    Text(deploy.name)
                        .font(.widgetStrong(14))
                        .lineLimit(1)
                    if family == .systemLarge {
                        Text(deploy.machine)
                            .font(.widget(12))
                            .foregroundStyle(palette.muted)
                            .lineLimit(1)
                    }
                }
                Spacer(minLength: 8)
                Text(state.word)
                    .font(.widget(13))
                    .foregroundStyle(state == .failed ? palette.bad : palette.muted)
                Text(deploy.at.map { ago($0) } ?? "")
                    .font(.widget(13))
                    .foregroundStyle(palette.muted)
                    .frame(width: 34, alignment: .trailing)
            }
            .frame(minHeight: 22)
        }
    }
}

/// A deploy's state in a word.
enum DeployState {
    case live, rolledBack, going, failed, stopped

    init(_ deploy: Feed.Workspace.Deploy) {
        switch deploy.state {
        case "succeeded": self = deploy.rollback ? .rolledBack : .live
        case "failed", "timed_out", "refused", "stale": self = .failed
        case "cancelled": self = .stopped
        default: self = .going
        }
    }

    var word: String {
        switch self {
        case .live: return "Live"
        case .rolledBack: return "Rolled back"
        case .going: return "Deploying"
        case .failed: return "Failed"
        case .stopped: return "Cancelled"
        }
    }

    func colour(_ palette: Palette) -> Color {
        switch self {
        case .live, .rolledBack: return palette.good
        case .going: return palette.busy
        case .failed: return palette.bad
        case .stopped: return palette.muted
        }
    }
}
