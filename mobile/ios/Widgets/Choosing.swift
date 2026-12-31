import AppIntents
import WidgetKit

// What someone can change by holding a widget and pressing Edit: which machine, monitor or workspace,
// what it shows, and how it looks.

// MARK: What there is to pick

struct MachineChoice: AppEntity {
    static let typeDisplayRepresentation: TypeDisplayRepresentation = "Machine"
    static let defaultQuery = MachineChoices()

    var id: Int
    var name: String
    var workspace: String

    var displayRepresentation: DisplayRepresentation {
        DisplayRepresentation(title: "\(name)", subtitle: "\(workspace)")
    }

    init(_ item: Choices.Item) {
        id = item.id
        name = item.name
        workspace = item.workspaceName
    }

    init(id: Int) {
        self.id = id
        name = "Machine \(id)"
        workspace = ""
    }
}

struct MachineChoices: EntityStringQuery {
    /// iOS asks this each time it draws the widget, so it never waits for the panel, and never drops a
    /// choice it can't name.
    func entities(for ids: [Int]) async throws -> [MachineChoice] {
        let known = Panel.keptChoices?.machines ?? []

        return ids.map { id in known.first { $0.id == id }.map(MachineChoice.init) ?? MachineChoice(id: id) }
    }

    func entities(matching string: String) async throws -> [MachineChoice] {
        try await Panel.choices(string).machines.map(MachineChoice.init)
    }

    func suggestedEntities() async throws -> [MachineChoice] {
        try await Panel.choices().machines.map(MachineChoice.init)
    }

    func defaultResult() async -> MachineChoice? {
        try? await suggestedEntities().first
    }
}

struct MonitorChoice: AppEntity {
    static let typeDisplayRepresentation: TypeDisplayRepresentation = "Monitor"
    static let defaultQuery = MonitorChoices()

    var id: Int
    var name: String
    var workspace: String

    var displayRepresentation: DisplayRepresentation {
        DisplayRepresentation(title: "\(name)", subtitle: "\(workspace)")
    }

    init(_ item: Choices.Item) {
        id = item.id
        name = item.name
        workspace = item.workspaceName
    }

    init(id: Int) {
        self.id = id
        name = "Monitor \(id)"
        workspace = ""
    }
}

struct MonitorChoices: EntityStringQuery {
    func entities(for ids: [Int]) async throws -> [MonitorChoice] {
        let known = Panel.keptChoices?.monitors ?? []

        return ids.map { id in known.first { $0.id == id }.map(MonitorChoice.init) ?? MonitorChoice(id: id) }
    }

    func entities(matching string: String) async throws -> [MonitorChoice] {
        try await Panel.choices(string).monitors.map(MonitorChoice.init)
    }

    func suggestedEntities() async throws -> [MonitorChoice] {
        try await Panel.choices().monitors.map(MonitorChoice.init)
    }

    func defaultResult() async -> MonitorChoice? {
        try? await suggestedEntities().first
    }
}

struct WorkspaceChoice: AppEntity {
    static let typeDisplayRepresentation: TypeDisplayRepresentation = "Workspace"
    static let defaultQuery = WorkspaceChoices()

    var id: String
    var name: String

    var displayRepresentation: DisplayRepresentation {
        DisplayRepresentation(title: "\(name)")
    }
}

struct WorkspaceChoices: EntityQuery {
    func entities(for ids: [String]) async throws -> [WorkspaceChoice] {
        let known = Panel.keptChoices?.workspaces ?? []

        return ids.map { id in WorkspaceChoice(id: id, name: known.first { $0.id == id }?.name ?? id) }
    }

    func suggestedEntities() async throws -> [WorkspaceChoice] {
        try await Panel.choices().workspaces.map { WorkspaceChoice(id: $0.id, name: $0.name) }
    }

    func defaultResult() async -> WorkspaceChoice? {
        try? await suggestedEntities().first
    }
}

/// One number on a widget someone puts together themselves.
struct TileChoice: AppEntity {
    static let typeDisplayRepresentation: TypeDisplayRepresentation = "Number"
    static let defaultQuery = TileChoices()

    var id: String
    var title: String
    var place: String

    var displayRepresentation: DisplayRepresentation {
        DisplayRepresentation(title: "\(title)", subtitle: "\(place)")
    }

    init(_ tile: Tile, _ choices: Choices?) {
        id = tile.id
        switch tile {
        case let .machine(machine, metric):
            let known = choices?.machines.first { $0.id == machine }
            title = "\(known?.name ?? "Machine \(machine)") \(metric.name)"
            place = known?.workspaceName ?? ""
        case let .monitor(monitor):
            let known = choices?.monitors.first { $0.id == monitor }
            title = known?.name ?? "Monitor \(monitor)"
            place = known?.workspaceName ?? ""
        case let .workspace(slug, fact):
            title = fact.name
            place = choices?.workspaces.first { $0.id == slug }?.name ?? slug
        }
    }
}

struct TileChoices: EntityStringQuery {
    func entities(for ids: [String]) async throws -> [TileChoice] {
        let known = Panel.keptChoices

        return ids.compactMap(Tile.init(id:)).map { TileChoice($0, known) }
    }

    func entities(matching string: String) async throws -> ItemCollection<TileChoice> {
        // The names of the numbers aren't on the panel, so "cpu" or "problems" is looked for here.
        let found = try await Panel.choices(string)
        let all = try await Panel.choices()
        let facts = Self.tiles(all).filter { $0.title.localizedCaseInsensitiveContains(string) }
        let known = Set(facts.map(\.id))

        return Self.sections(facts + Self.tiles(found, workspaces: false).filter { !known.contains($0.id) })
    }

    func suggestedEntities() async throws -> ItemCollection<TileChoice> {
        Self.sections(Self.tiles(try await Panel.choices()))
    }

    private static func tiles(_ choices: Choices, workspaces: Bool = true) -> [TileChoice] {
        var tiles: [Tile] = []
        if workspaces {
            tiles += choices.workspaces.flatMap { workspace in Fact.allCases.map { Tile.workspace(workspace.id, $0) } }
        }
        tiles += choices.monitors.map { .monitor($0.id) }
        tiles += choices.machines.flatMap { machine in Metric.allCases.map { Tile.machine(machine.id, $0) } }

        return tiles.map { TileChoice($0, choices) }
    }

    private static func sections(_ tiles: [TileChoice]) -> ItemCollection<TileChoice> {
        func section(_ title: LocalizedStringResource, _ kind: String) -> ItemSection<TileChoice> {
            ItemSection(title, items: tiles.filter { $0.id.hasPrefix(kind) }.map { IntentItem($0) })
        }

        return ItemCollection(sections: [
            section("Workspaces", "workspace:"),
            section("Monitors", "monitor:"),
            section("Machines", "machine:"),
        ])
    }
}

/// Which number a tile shows, as text that fits in the widget's settings.
enum Tile: Hashable {
    case machine(Int, Metric)
    case monitor(Int)
    case workspace(String, Fact)

    init?(id: String) {
        let parts = id.split(separator: ":").map(String.init)
        switch (parts.first, parts.count) {
        case ("machine", 3):
            guard let machine = Int(parts[1]), let metric = Metric(rawValue: parts[2]) else { return nil }
            self = .machine(machine, metric)
        case ("monitor", 2):
            guard let monitor = Int(parts[1]) else { return nil }
            self = .monitor(monitor)
        case ("workspace", 3):
            guard let fact = Fact(rawValue: parts[2]) else { return nil }
            self = .workspace(parts[1], fact)
        default:
            return nil
        }
    }

    var id: String {
        switch self {
        case let .machine(machine, metric): return "machine:\(machine):\(metric.rawValue)"
        case let .monitor(monitor): return "monitor:\(monitor)"
        case let .workspace(slug, fact): return "workspace:\(slug):\(fact.rawValue)"
        }
    }
}

enum Fact: String, CaseIterable {
    case machines, problems, monitors, uptime, deploy

    var name: String {
        switch self {
        case .machines: return "Machines online"
        case .problems: return "Problems"
        case .monitors: return "Monitors up"
        case .uptime: return "Uptime"
        case .deploy: return "Last deploy"
        }
    }
}

enum Metric: String, CaseIterable, AppEnum {
    case cpu, memory, disk

    static let typeDisplayRepresentation: TypeDisplayRepresentation = "Number"
    static let caseDisplayRepresentations: [Metric: DisplayRepresentation] = [.cpu: "CPU", .memory: "Memory", .disk: "Disk"]

    var name: String {
        switch self {
        case .cpu: return "CPU"
        case .memory: return "Memory"
        case .disk: return "Disk"
        }
    }

    func of(_ machine: Feed.Machine) -> Int? {
        switch self {
        case .cpu: return machine.cpu
        case .memory: return machine.memory
        case .disk: return machine.disk
        }
    }

    func history(_ machine: Feed.Machine) -> [Int?] {
        switch self {
        case .cpu: return machine.history.cpu
        case .memory: return machine.history.memory
        case .disk: return machine.history.disk
        }
    }
}

enum Look: String, AppEnum {
    case automatic, light, dark, blue

    static let typeDisplayRepresentation: TypeDisplayRepresentation = "Colour"
    static let caseDisplayRepresentations: [Look: DisplayRepresentation] = [
        .automatic: "Same as the phone", .light: "Light", .dark: "Dark", .blue: "Blue",
    ]
}

// MARK: Each widget's settings

/// A widget's settings: what to read for them, and what to pick when nothing was picked yet.
protocol WidgetSettings: WidgetConfigurationIntent {
    var look: Look { get }

    func ask(_ family: WidgetFamily, choices: () async throws -> Choices) async throws -> Ask
}

struct MachineSettings: WidgetSettings {
    static let title: LocalizedStringResource = "Machine"
    static let description = IntentDescription("One machine, and how hard it’s working.")

    @Parameter(title: "Machine") var machine: MachineChoice?
    @Parameter(title: "Show", default: .cpu) var metric: Metric
    @Parameter(title: "Colour", default: .automatic) var look: Look

    func ask(_ family: WidgetFamily, choices: () async throws -> Choices) async throws -> Ask {
        if let machine {
            return Ask(machines: [machine.id])
        }

        return Ask(machines: try await choices().machines.prefix(1).map(\.id))
    }
}

struct MonitorSettings: WidgetSettings {
    static let title: LocalizedStringResource = "Monitor"
    static let description = IntentDescription("Whether a site is up, and how fast it answers.")

    @Parameter(title: "Monitor") var monitor: MonitorChoice?
    @Parameter(title: "Colour", default: .automatic) var look: Look

    func ask(_ family: WidgetFamily, choices: () async throws -> Choices) async throws -> Ask {
        if let monitor {
            return Ask(monitors: [monitor.id])
        }

        return Ask(monitors: try await choices().monitors.prefix(1).map(\.id))
    }
}

struct WorkspaceSettings: WidgetSettings {
    static let title: LocalizedStringResource = "Workspace"
    static let description = IntentDescription("Everything in a workspace.")

    @Parameter(title: "Workspace") var workspace: WorkspaceChoice?
    @Parameter(title: "Colour", default: .automatic) var look: Look

    func ask(_ family: WidgetFamily, choices: () async throws -> Choices) async throws -> Ask {
        if let workspace {
            return Ask(workspaces: [workspace.id])
        }

        return Ask(workspaces: try await choices().workspaces.prefix(1).map(\.id))
    }
}

struct CustomSettings: WidgetSettings {
    static let title: LocalizedStringResource = "Your own"
    static let description = IntentDescription("The numbers you pick, from any machine, monitor or workspace.")

    @Parameter(title: "Name") var name: String?
    @Parameter(title: "Numbers", size: [.systemSmall: 2, .systemMedium: 4, .systemLarge: 8]) var tiles: [TileChoice]?
    @Parameter(title: "Colour", default: .automatic) var look: Look

    static func room(_ family: WidgetFamily) -> Int {
        switch family {
        case .systemSmall: return 2
        case .systemLarge: return 8
        default: return 4
        }
    }

    /// What it shows until someone picks: the workspace, then its first machine.
    static func start(_ choices: Choices, _ family: WidgetFamily) -> [Tile] {
        var tiles: [Tile] = []
        if let workspace = choices.workspaces.first {
            tiles += [.workspace(workspace.id, .machines), .workspace(workspace.id, .problems)]
        }
        for machine in choices.machines.prefix(2) {
            tiles += [.machine(machine.id, .cpu), .machine(machine.id, .memory), .machine(machine.id, .disk)]
        }

        return Array(tiles.prefix(room(family)))
    }

    func ask(_ family: WidgetFamily, choices: () async throws -> Choices) async throws -> Ask {
        let picked = (tiles ?? []).compactMap { Tile(id: $0.id) }
        let shown = picked.isEmpty ? Self.start(try await choices(), family) : picked

        return Ask(
            machines: shown.compactMap { if case let .machine(id, _) = $0 { id } else { nil } },
            monitors: shown.compactMap { if case let .monitor(id) = $0 { id } else { nil } },
            workspaces: shown.compactMap { if case let .workspace(id, _) = $0 { id } else { nil } },
            tiles: shown
        )
    }
}
