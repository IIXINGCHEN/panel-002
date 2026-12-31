import CryptoKit
import Foundation

/// What the panel sends the widgets (App\Support\Widgets\WidgetFeed).
struct Feed: Codable {
    var machines: [Machine] = []
    var monitors: [Monitor] = []
    var workspaces: [Workspace] = []

    enum Load: String, Codable {
        case online, offline, connecting
    }

    struct Machine: Codable {
        var id: Int
        var name: String
        var state: Load
        var cpu: Int?
        var memory: Int?
        var disk: Int?
        var path: String
        var seenAt: Date?
        var history: History

        struct History: Codable {
            var cpu: [Int?] = []
            var memory: [Int?] = []
            var disk: [Int?] = []
        }
    }

    struct Monitor: Codable {
        enum State: String, Codable {
            case up, down, paused, waiting
        }

        var id: Int
        var name: String
        var state: State
        var ms: Int?
        var uptime: Double?
        var since: Date?
        var path: String
        var history: [Int?]
    }

    struct Workspace: Codable {
        struct Machines: Codable {
            var total: Int
            var online: Int
        }

        struct Monitors: Codable {
            var total: Int
            var down: Int
        }

        struct Problems: Codable {
            var critical: Int
            var warning: Int
            var list: [Problem]

            var count: Int { critical + warning }
        }

        struct Problem: Codable, Identifiable {
            var id: String
            var title: String
            var severity: String
            var since: Date?
            var path: String
        }

        struct Busy: Codable, Identifiable {
            var id: Int
            var name: String
            var state: Load
            var cpu: Int?
            var path: String
        }

        struct Deploy: Codable, Identifiable {
            var id: String
            var name: String
            var machine: String
            var rollback: Bool
            var state: String
            var at: Date?
            var path: String
        }

        var id: String
        var name: String
        var path: String
        var machines: Machines
        var monitors: Monitors
        var uptime: Double?
        var problems: Problems
        var busiest: [Busy]
        var deploys: [Deploy]
    }
}

/// What someone can pick from while they edit a widget.
struct Choices: Codable {
    struct Workspace: Codable {
        var id: String
        var name: String
    }

    struct Item: Codable {
        var id: Int
        var name: String
        var workspace: String
        var workspaceName: String
    }

    var workspaces: [Workspace] = []
    var machines: [Item] = []
    var monitors: [Item] = []
}

/// What a widget wants to read.
struct Ask {
    var machines: [Int] = []
    var monitors: [Int] = []
    var workspaces: [String] = []
    /// The numbers a custom widget shows, in order.
    var tiles: [Tile] = []

    var isEmpty: Bool { machines.isEmpty && monitors.isEmpty && workspaces.isEmpty }

    var query: [URLQueryItem] {
        [
            URLQueryItem(name: "machines", value: Self.list(machines.map(String.init))),
            URLQueryItem(name: "monitors", value: Self.list(monitors.map(String.init))),
            URLQueryItem(name: "workspaces", value: Self.list(workspaces)),
        ].filter { $0.value?.isEmpty == false }
    }

    private static func list(_ ids: [String]) -> String {
        Array(Set(ids)).sorted().joined(separator: ",")
    }
}

/// Why there's nothing to show.
enum Notice: Error {
    /// Nobody is signed in to the app, or this phone was signed out.
    case signedOut
    /// A self-hosted panel from before widgets.
    case oldPanel
    case unreachable
    /// There's no machine, monitor or workspace to show.
    case nothing
    /// The one this widget showed was removed.
    case gone
}

/// The panel, read with this phone's widget key.
enum Panel {
    /// What was last read, for when the panel can't be reached.
    private struct Kept<Value: Codable>: Codable {
        var at: Date
        var value: Value
    }

    static func feed(_ ask: Ask) async throws -> (feed: Feed, at: Date) {
        let kept = "feed" + ask.query.map { "-\($0.value ?? "")" }.joined()
        do {
            let feed: Feed = try await get("api/app/widgets", ask.query)
            keep(feed, as: kept)

            return (feed, .now)
        } catch Notice.unreachable {
            guard let old: Kept<Feed> = recall(kept) else {
                throw Notice.unreachable
            }

            return (old.value, old.at)
        }
    }

    static func choices(_ search: String = "") async throws -> Choices {
        let choices: Choices = try await get("api/app/widgets/choices", search.isEmpty ? [] : [URLQueryItem(name: "q", value: search)])
        if search.isEmpty {
            keep(choices, as: "choices")
        }

        return choices
    }

    /// The names from last time: iOS asks for them each time it draws a widget, even with no connection.
    static var keptChoices: Choices? {
        (recall("choices") as Kept<Choices>?)?.value
    }

    private static func get<Value: Decodable>(_ path: String, _ query: [URLQueryItem]) async throws -> Value {
        guard let access = WidgetKey.load() else {
            forget()
            throw Notice.signedOut
        }
        guard let key = access.key else {
            throw Notice.oldPanel
        }

        var address = URLComponents(url: access.panel.appendingPathComponent(path), resolvingAgainstBaseURL: false)
        address?.queryItems = query.isEmpty ? nil : query
        guard let url = address?.url else {
            throw Notice.unreachable
        }
        var request = URLRequest(url: url, cachePolicy: .reloadIgnoringLocalCacheData, timeoutInterval: 15)
        request.setValue("Bearer \(key)", forHTTPHeaderField: "Authorization")
        request.setValue("application/json", forHTTPHeaderField: "Accept")

        guard let (data, response) = try? await URLSession.shared.data(for: request),
              let status = (response as? HTTPURLResponse)?.statusCode
        else {
            throw Notice.unreachable
        }
        switch status {
        case 200: break
        case 401, 403:
            forget()
            throw Notice.signedOut
        case 404, 405: throw Notice.oldPanel
        default: throw Notice.unreachable
        }

        let decoder = JSONDecoder()
        decoder.dateDecodingStrategy = .iso8601
        guard let value = try? decoder.decode(Value.self, from: data) else {
            throw Notice.unreachable
        }

        return value
    }

    /// Where the widgets keep what they last read. It isn't backed up.
    private static var folder: URL {
        URL.cachesDirectory.appending(path: "panel", directoryHint: .isDirectory)
    }

    /// Named after the key it was read with too, so nobody sees what the last person signed in to this phone had.
    private static func file(_ name: String) -> URL? {
        guard let key = WidgetKey.load()?.key else {
            return nil
        }
        let hash = SHA256.hash(data: Data("\(key) \(name)".utf8)).map { String(format: "%02x", $0) }.joined()

        return folder.appending(path: hash + ".json")
    }

    private static func forget() {
        try? FileManager.default.removeItem(at: folder)
    }

    private static func keep<Value: Codable>(_ value: Value, as name: String) {
        guard let file = file(name), let data = try? JSONEncoder().encode(Kept(at: .now, value: value)) else {
            return
        }
        try? FileManager.default.createDirectory(at: folder, withIntermediateDirectories: true)
        try? data.write(to: file, options: [.atomic, .completeFileProtectionUntilFirstUserAuthentication])
    }

    private static func recall<Value: Codable>(_ name: String) -> Kept<Value>? {
        file(name).flatMap { try? Data(contentsOf: $0) }.flatMap { try? JSONDecoder().decode(Kept<Value>.self, from: $0) }
    }
}
