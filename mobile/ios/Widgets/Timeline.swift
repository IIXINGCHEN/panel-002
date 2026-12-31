import AppIntents
import SwiftUI
import WidgetKit

/// One drawing of a widget.
struct Drawing<Settings: WidgetSettings>: TimelineEntry {
    enum Content {
        case feed(Feed, tiles: [Tile], at: Date)
        case notice(Notice)
    }

    let date: Date
    let settings: Settings
    let content: Content
}

struct Drawings<Settings: WidgetSettings>: AppIntentTimelineProvider {
    /// What the widget gallery shows before anyone is signed in.
    let sample: Feed
    var sampleTiles: [Tile] = []

    /// iOS decides when a widget may read again; this is as often as it usually allows.
    private static var again: TimeInterval { 15 * 60 }

    func placeholder(in context: Context) -> Drawing<Settings> {
        Drawing(date: .now, settings: Settings(), content: .feed(sample, tiles: sampleTiles, at: .now))
    }

    func snapshot(for settings: Settings, in context: Context) async -> Drawing<Settings> {
        let drawing = await draw(settings, context.family)
        if context.isPreview, case .notice = drawing.content {
            return placeholder(in: context)
        }

        return drawing
    }

    func timeline(for settings: Settings, in context: Context) async -> Timeline<Drawing<Settings>> {
        Timeline(entries: [await draw(settings, context.family)], policy: .after(.now.addingTimeInterval(Self.again)))
    }

    private func draw(_ settings: Settings, _ family: WidgetFamily) async -> Drawing<Settings> {
        func drawing(_ content: Drawing<Settings>.Content) -> Drawing<Settings> {
            Drawing(date: .now, settings: settings, content: content)
        }
        do {
            let ask = try await settings.ask(family) { try await Panel.choices() }
            guard !ask.isEmpty else {
                return drawing(.notice(.nothing))
            }
            let (feed, at) = try await Panel.feed(ask)

            return drawing(feed.machines.isEmpty && feed.monitors.isEmpty && feed.workspaces.isEmpty
                ? .notice(.gone)
                : .feed(feed, tiles: ask.tiles, at: at))
        } catch {
            return drawing(.notice(error as? Notice ?? .unreachable))
        }
    }
}

/// The time on a widget is also a button: it reads the panel again.
struct Refresh: AppIntent {
    static let title: LocalizedStringResource = "Refresh"
    static let isDiscoverable = false

    func perform() async throws -> some IntentResult {
        // iOS draws the widget again once this returns.
        .result()
    }
}

enum Open {
    /// Opens a page of the panel in the app (AppModel.open(link:)).
    static func page(_ path: String) -> URL {
        var link = URLComponents()
        link.scheme = "serveros"
        link.host = "open"
        link.queryItems = [URLQueryItem(name: "path", value: path)]

        return link.url ?? URL(string: "serveros://open")!
    }
}
