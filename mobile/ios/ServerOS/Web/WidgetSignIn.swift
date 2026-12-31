import UIKit
import WebKit
import WidgetKit

/// Gets the home screen widgets their key. iOS draws them without opening the app, so they can't use
/// the page's sign-in: the panel gives this phone a key of its own that only reads what they show.
///
/// It's asked for from a separate script world, which the page's own scripts can't see into, so the key
/// never passes through the page or the bridge.
@MainActor
enum WidgetSignIn {
    private static let ask = """
        const cookie = document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='));
        const response = await fetch('/settings/widgets', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': decodeURIComponent(cookie ? cookie.slice(11) : ''),
            },
            body: JSON.stringify({ current, name }),
        });
        return JSON.stringify({ status: response.status, key: response.ok ? (await response.json()).key : null });
        """

    private struct Answer: Decodable {
        let status: Int
        let key: String?
    }

    /// Once a sign-in has landed on a page. The page may still be on its way, so it waits for it.
    static func start(_ web: WKWebView?, panel: URL) async {
        for _ in 0 ..< 5 {
            try? await Task.sleep(for: .seconds(1.5))
            guard let web, let url = web.url, PanelAddress.sameOrigin(url, panel), !AppModel.isSignInPage(url) else {
                return
            }
            if !web.isLoading, await get(web, panel: panel) {
                return
            }
        }
    }

    private static func get(_ web: WKWebView, panel: URL) async -> Bool {
        let kept = WidgetKey.load()
        let current = kept?.panel == panel ? kept?.key : nil
        let result = try? await web.callAsyncJavaScript(
            ask,
            arguments: ["current": current ?? NSNull(), "name": UIDevice.current.model],
            in: nil,
            contentWorld: .defaultClient
        )
        guard let text = result as? String, let answer = try? JSONDecoder().decode(Answer.self, from: Data(text.utf8)) else {
            return false
        }

        switch answer.status {
        case 200:
            if let key = answer.key {
                WidgetKey(panel: panel, key: key).save()
                WidgetCenter.shared.reloadAllTimelines()
            }
        case 404, 405:
            // A panel from before widgets: they say so.
            WidgetKey(panel: panel, key: nil).save()
            WidgetCenter.shared.reloadAllTimelines()
        default:
            return false
        }

        return true
    }

    /// The app was pointed at another panel: this one's key stops working, and the widgets empty.
    static func forget() {
        if let kept = WidgetKey.load(), let key = kept.key {
            var request = URLRequest(url: kept.panel.appendingPathComponent("api/app/widgets"))
            request.httpMethod = "DELETE"
            request.setValue("Bearer \(key)", forHTTPHeaderField: "Authorization")
            request.setValue("application/json", forHTTPHeaderField: "Accept")
            URLSession.shared.dataTask(with: request).resume()
        }
        WidgetKey.forget()
        WidgetCenter.shared.reloadAllTimelines()
    }
}
