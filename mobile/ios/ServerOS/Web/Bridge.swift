import UIKit
import WebKit

/// What the panel can ask of the app (resources/js/native/bridge.ts on the panel's side).
///
/// It only listens to the main frame of the panel this app was pointed at, compared by scheme,
/// host and port. Frames inside the page, other sites and anything it doesn't know are dropped.
/// The one thing it answers is "push", with this phone's push token: an address only the panel's
/// own Apple key can send to. Nothing else goes back to the page, so no key or password can leak.
enum Bridge {
    static let name = "serveros"

    private struct Message: Decodable {
        let v: Int
        let type: String
        let style: String?
        let after: Double?
        let ask: Bool?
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
        case "push":
            guard let page = message.webView else {
                return
            }
            let ask = decoded.ask ?? false
            Task { [weak page] in
                let answer = await Push.answer(ask: ask)
                await tell(page, "serveros:push", answer, panel: panel)
            }
        default:
            break
        }
    }

    /// Sends an event to the panel's page, if it's still the panel's page once the answer is in.
    @MainActor
    private static func tell(_ page: WKWebView?, _ event: String, _ detail: [String: Any], panel: URL) async {
        guard let page, let url = page.url, PanelAddress.sameOrigin(url, panel) else {
            return
        }
        // Passed as arguments, never written into the script.
        _ = try? await page.callAsyncJavaScript(
            "window.dispatchEvent(new CustomEvent(event, { detail }))",
            arguments: ["event": event, "detail": detail],
            in: nil,
            contentWorld: .page
        )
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
