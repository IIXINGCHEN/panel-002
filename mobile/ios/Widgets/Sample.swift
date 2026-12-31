import Foundation

// What the widget gallery shows before someone is signed in: the same made-up workspace as the demo on
// serveros.com.

extension Feed {
    static var sample: Feed {
        let hour: TimeInterval = 3600
        let cpu = [22, 24, 21, 27, 31, 29, 34, 38, 33, 30, 28, 35, 41, 46, 52, 48, 44, 39, 36, 40, 45, 49, 43, 38, 34, 37, 42, 47, 44, 42]
        let ms = [118, 121, 116, 124, 130, 127, 119, 122, 140, 151, 138, 129, 125, 120, 118, 117, 126, 133, 128, 121, 119, 123, 131, 144, 136, 127, 122, 120, 118, 124]

        return Feed(
            machines: [
                Machine(id: 1, name: "web-1", state: .online, cpu: 42, memory: 61, disk: 38, path: "/", seenAt: .now, history: .init(cpu: cpu, memory: cpu.map { $0 / 4 + 50 }, disk: cpu.map { _ in 38 })),
                Machine(id: 2, name: "db-1", state: .online, cpu: 18, memory: 74, disk: 55, path: "/", seenAt: .now, history: .init()),
            ],
            monitors: [
                Monitor(id: 1, name: "Shop", state: .up, ms: 124, uptime: 99.98, since: .now, path: "/", history: ms),
            ],
            workspaces: [
                Workspace(
                    id: "acme", name: "Acme", path: "/",
                    machines: .init(total: 6, online: 6), monitors: .init(total: 12, down: 0), uptime: 99.98,
                    problems: .init(critical: 0, warning: 0, list: []),
                    busiest: [("web-1", 42), ("worker-1", 37), ("web-2", 29), ("db-1", 18), ("cache-1", 9), ("staging-1", 4)].enumerated().map {
                        .init(id: $0.offset, name: $0.element.0, state: .online, cpu: $0.element.1, path: "/")
                    },
                    deploys: [("shop", "web-1", 0.4), ("api", "web-2", 2), ("docs", "web-1", 5), ("worker", "worker-1", 22), ("admin", "web-2", 30), ("shop", "web-1", 49)].enumerated().map {
                        .init(id: "\($0.offset)", name: $0.element.0, machine: $0.element.1, rollback: false, state: "succeeded", at: .now.addingTimeInterval(-hour * $0.element.2), path: "/")
                    }
                ),
            ]
        )
    }
}

extension Tile {
    static let sample: [Tile] = [
        .workspace("acme", .machines), .workspace("acme", .problems), .machine(1, .cpu), .monitor(1),
        .machine(1, .memory), .machine(1, .disk), .workspace("acme", .uptime), .workspace("acme", .deploy),
    ]
}
