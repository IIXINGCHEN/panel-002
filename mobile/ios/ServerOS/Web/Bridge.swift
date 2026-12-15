import UIKit
import WebKit

/// What the panel can ask of the app (resources/js/native/bridge.ts on the panel's side).
///
/// It only listens to the main frame of the panel this app was pointed at, compared by scheme,
/// host and port. Frames inside the page, other sites and anything it doesn't know are dropped.
/// Nothing here returns anything to the page, so nothing can leak a key or a token.
enum Bridge {
    static let name = "serveros"

    private struct Message: Decodable {
        let v: Int
        let type: String
        let style: String?
        let after: Double?
        let notification: Notifications.Payload?
    }

    static func accepts(_ message: WKScriptMessage, from panel: URL) -> Bool {
        guard message.name == name, message.frameInfo.isMainFrame else {
            return false
        }

        let origin = message.frameInfo.securityOrigin
        let scheme = origin.protocol.lowercased()
        let port = origin.port == 0 ? (scheme == "http" ? 80 : 443) : origin.port

        return scheme == panel.scheme?.lowercased()
            && origin.host.lowercased() == panel.host?.lowercased()
            && port == PanelAddress.port(panel)
    }

    @MainActor
    static func handle(_ message: WKScriptMessage, panel: URL) {
        guard let text = message.body as? String,
              let data = text.data(using: .utf8),
              let decoded = try? JSONDecoder().decode(Message.self, from: data),
              decoded.v == 1
        else {
            return
        }

        switch decoded.type {
        case "haptic":
            Haptics.play(decoded.style ?? "")
        case "notify":
            if let payload = decoded.notification {
                Task { await Notifications.scheduleTest(payload, after: decoded.after ?? 5, panel: panel) }
            }
        default:
            break
        }
    }
}

@MainActor
enum Haptics {
    static func play(_ style: String) {
        switch style {
        case "selection": UISelectionFeedbackGenerator().selectionChanged()
        case "light": UIImpactFeedbackGenerator(style: .light).impactOccurred()
        case "medium": UIImpactFeedbackGenerator(style: .medium).impactOccurred()
        case "success": UINotificationFeedbackGenerator().notificationOccurred(.success)
        case "warning": UINotificationFeedbackGenerator().notificationOccurred(.warning)
        case "error": UINotificationFeedbackGenerator().notificationOccurred(.error)
        default: break
        }
    }
}
