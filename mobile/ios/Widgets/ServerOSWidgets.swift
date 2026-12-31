import SwiftUI
import WidgetKit

@main
struct ServerOSWidgetBundle: WidgetBundle {
    var body: some Widget {
        StatusWidget()
        CustomWidget()
        MachineWidget()
        MonitorWidget()
        DeploysWidget()
    }
}

struct StatusWidget: Widget {
    var body: some WidgetConfiguration {
        AppIntentConfiguration(kind: "status", intent: WorkspaceSettings.self, provider: Drawings(sample: .sample)) { drawing in
            Drawn(drawing) { feed, _, at, family in
                if let workspace = feed.workspaces.first {
                    StatusView(workspace: workspace, at: at, family: family)
                        .widgetURL(Open.page(workspace.path))
                }
            }
        }
        .configurationDisplayName("Murphy")
        .description("Tells you if anything is wrong, and what.")
        .supportedFamilies([.systemSmall, .systemMedium, .systemLarge, .accessoryRectangular, .accessoryInline])
    }
}

struct CustomWidget: Widget {
    var body: some WidgetConfiguration {
        AppIntentConfiguration(kind: "custom", intent: CustomSettings.self, provider: Drawings(sample: .sample, sampleTiles: Tile.sample)) { drawing in
            Drawn(drawing) { feed, tiles, at, family in
                CustomView(feed: feed, tiles: tiles, name: drawing.settings.name, at: at, family: family)
            }
        }
        .configurationDisplayName("Your own")
        .description("Pick the numbers you want, from any machine, monitor or workspace.")
        .supportedFamilies([.systemSmall, .systemMedium, .systemLarge])
    }
}

struct MachineWidget: Widget {
    var body: some WidgetConfiguration {
        AppIntentConfiguration(kind: "machine", intent: MachineSettings.self, provider: Drawings(sample: .sample)) { drawing in
            Drawn(drawing) { feed, _, at, family in
                if let machine = feed.machines.first {
                    MachineView(machine: machine, metric: drawing.settings.metric, at: at, family: family)
                        .widgetURL(Open.page(machine.path))
                }
            }
        }
        .configurationDisplayName("Machine")
        .description("One machine’s CPU, memory and disk.")
        .supportedFamilies([.systemSmall, .systemMedium, .accessoryCircular, .accessoryRectangular, .accessoryInline])
    }
}

struct MonitorWidget: Widget {
    var body: some WidgetConfiguration {
        AppIntentConfiguration(kind: "monitor", intent: MonitorSettings.self, provider: Drawings(sample: .sample)) { drawing in
            Drawn(drawing) { feed, _, at, family in
                if let monitor = feed.monitors.first {
                    MonitorView(monitor: monitor, at: at, family: family)
                        .widgetURL(Open.page(monitor.path))
                }
            }
        }
        .configurationDisplayName("Monitor")
        .description("Whether a site is up, and how fast it answers.")
        .supportedFamilies([.systemSmall, .systemMedium, .accessoryRectangular, .accessoryInline])
    }
}

struct DeploysWidget: Widget {
    var body: some WidgetConfiguration {
        AppIntentConfiguration(kind: "deploys", intent: WorkspaceSettings.self, provider: Drawings(sample: .sample)) { drawing in
            Drawn(drawing) { feed, _, at, family in
                if let workspace = feed.workspaces.first {
                    DeploysView(workspace: workspace, at: at, family: family)
                        .widgetURL(Open.page(workspace.path + "/deployments"))
                }
            }
        }
        .configurationDisplayName("Deploys")
        .description("What went live, and what didn’t.")
        .supportedFamilies([.systemMedium, .systemLarge])
    }
}

/// A widget with something to show, or why it has nothing.
private struct Drawn<Settings: WidgetSettings, Content: View>: View {
    let drawing: Drawing<Settings>
    @ViewBuilder let content: (Feed, [Tile], Date, WidgetFamily) -> Content

    @Environment(\.widgetFamily) private var family

    init(_ drawing: Drawing<Settings>, @ViewBuilder content: @escaping (Feed, [Tile], Date, WidgetFamily) -> Content) {
        self.drawing = drawing
        self.content = content
    }

    var body: some View {
        Dressed(look: drawing.settings.look) {
            switch drawing.content {
            case let .feed(feed, tiles, at): content(feed, tiles, at, family)
            case let .notice(notice): NoticeView(notice: notice, family: family)
            }
        }
    }
}
