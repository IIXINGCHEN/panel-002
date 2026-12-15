import SafariServices
import SwiftUI
import UIKit

/// Things shown over the panel by the system: other sites in an in-app Safari, files in the
/// share sheet, and the page's alert and confirm dialogs.
@MainActor
enum Outside {
    private static func top() -> UIViewController? {
        let scenes = UIApplication.shared.connectedScenes.compactMap { $0 as? UIWindowScene }
        let scene = scenes.first { $0.activationState == .foregroundActive } ?? scenes.first
        var controller = scene?.keyWindow?.rootViewController
        while let next = controller?.presentedViewController {
            controller = next
        }

        return controller
    }

    static func open(_ url: URL) {
        guard let scheme = url.scheme?.lowercased(), scheme == "https" || scheme == "http" else {
            UIApplication.shared.open(url)
            return
        }

        let safari = SFSafariViewController(url: url)
        safari.preferredControlTintColor = UIColor(Brand.royal)
        top()?.present(safari, animated: true)
    }

    static func share(_ file: URL) {
        guard let top = top() else {
            return
        }

        let sheet = UIActivityViewController(activityItems: [file], applicationActivities: nil)
        sheet.popoverPresentationController?.sourceView = top.view
        top.present(sheet, animated: true)
    }

    /// Notifications were turned off for the app: say so, with the way to the switch.
    static func notificationsOff() {
        guard let top = top() else {
            return
        }

        let alert = UIAlertController(
            title: "Notifications are off",
            message: "Turn on notifications for ServerOS in Settings to get alerts on this phone.",
            preferredStyle: .alert
        )
        alert.addAction(UIAlertAction(title: "Not now", style: .cancel))
        alert.addAction(UIAlertAction(title: "Open Settings", style: .default) { _ in
            if let url = URL(string: UIApplication.openSettingsURLString) {
                UIApplication.shared.open(url)
            }
        })
        top.present(alert, animated: true)
    }

    static func alert(_ message: String) async {
        await withCheckedContinuation { (done: CheckedContinuation<Void, Never>) in
            guard let top = top() else {
                done.resume()
                return
            }

            let alert = UIAlertController(title: nil, message: message, preferredStyle: .alert)
            alert.addAction(UIAlertAction(title: "OK", style: .default) { _ in done.resume() })
            top.present(alert, animated: true)
        }
    }

    static func confirm(_ message: String) async -> Bool {
        await withCheckedContinuation { (done: CheckedContinuation<Bool, Never>) in
            guard let top = top() else {
                done.resume(returning: false)
                return
            }

            let alert = UIAlertController(title: nil, message: message, preferredStyle: .alert)
            alert.addAction(UIAlertAction(title: "Cancel", style: .cancel) { _ in done.resume(returning: false) })
            alert.addAction(UIAlertAction(title: "OK", style: .default) { _ in done.resume(returning: true) })
            top.present(alert, animated: true)
        }
    }
}
