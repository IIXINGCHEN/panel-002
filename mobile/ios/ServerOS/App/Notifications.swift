import UIKit
import UserNotifications

/// Alerts on the phone. Real ones, which the panel sends through Apple (Push), and the test alerts
/// from Settings › Profile are shown and opened the same way: a locked phone shows only the title,
/// and a tap opens the page in `path`, on the panel this app is signed in to.
enum Notifications {
    static let category = "alert"

    struct Payload: Decodable {
        let title: String
        let body: String
        let path: String
        let thread: String
    }

    /// With previews hidden (the iPhone's default when locked), show the title and nothing else.
    static func registerCategories() {
        let alert = UNNotificationCategory(
            identifier: category,
            actions: [],
            intentIdentifiers: [],
            hiddenPreviewsBodyPlaceholder: "Unlock to see details",
            options: [.hiddenPreviewsShowTitle]
        )
        UNUserNotificationCenter.current().setNotificationCategories([alert])
    }

    /// A test alert from the panel, shown after a few seconds so there's time to lock the phone.
    /// It's dropped if anything looks wrong: a link off the panel, or text far longer than an alert's.
    @MainActor
    static func scheduleTest(_ payload: Payload, after seconds: Double, panel: URL) async {
        guard PanelAddress.page(payload.path, on: panel) != nil,
              !payload.title.isEmpty, payload.title.count <= 120,
              payload.body.count <= 400,
              payload.thread.count <= 120
        else {
            return
        }

        let center = UNUserNotificationCenter.current()
        guard await allowed(center) else {
            Outside.notificationsOff()
            return
        }

        let content = UNMutableNotificationContent()
        content.title = payload.title
        content.body = payload.body
        content.sound = .default
        content.threadIdentifier = payload.thread
        content.categoryIdentifier = category
        content.userInfo = ["path": payload.path]
        content.badge = NSNumber(value: await center.deliveredNotifications().count + 1)

        let trigger = UNTimeIntervalNotificationTrigger(timeInterval: min(max(seconds, 1), 60), repeats: false)
        // One pending test per thread: sending again replaces it, as a real alert's collapse id will.
        let request = UNNotificationRequest(identifier: "test.\(payload.thread)", content: content, trigger: trigger)

        do {
            try await center.add(request)
            UINotificationFeedbackGenerator().notificationOccurred(.success)
        } catch {
            UINotificationFeedbackGenerator().notificationOccurred(.error)
        }
    }

    /// Asks the first time, in context: when someone turns alerts on, or sends their first test.
    static func allowed(_ center: UNUserNotificationCenter = .current()) async -> Bool {
        switch await center.notificationSettings().authorizationStatus {
        case .authorized, .provisional, .ephemeral:
            return true
        case .notDetermined:
            return (try? await center.requestAuthorization(options: [.alert, .sound, .badge])) ?? false
        default:
            return false
        }
    }

    static func clearBadge() {
        UNUserNotificationCenter.current().setBadgeCount(0) { _ in }
    }
}

/// This phone's address at Apple's push service, for the panel to send alerts to.
///
/// Apple only gives one to a build signed with a paid developer account and Push.entitlements (see
/// README.md). Any other build is told there isn't one, and everything else works as it did.
@MainActor
enum Push {
    private static var waiting: [CheckedContinuation<String?, Never>] = []

    /// What the panel's page hears back (resources/js/native/push.ts).
    static func answer(ask: Bool) async -> [String: Any] {
        let status = await UNUserNotificationCenter.current().notificationSettings().authorizationStatus
        if status == .notDetermined && !ask {
            return ["state": "off"]
        }
        guard await Notifications.allowed() else {
            return ["state": "denied"]
        }
        guard let token = await token() else {
            return ["state": "unavailable"]
        }

        return [
            "state": "on",
            "token": token,
            "app": Bundle.main.bundleIdentifier ?? "",
            "sandbox": sandbox,
            "name": UIDevice.current.model,
        ]
    }

    /// Asked for each time, as Apple says to: it can change, and a kept one goes stale.
    private static func token() async -> String? {
        await withCheckedContinuation { continuation in
            waiting.append(continuation)
            UIApplication.shared.registerForRemoteNotifications()
        }
    }

    static func received(_ token: Data?) {
        let text = token?.map { String(format: "%02x", $0) }.joined()
        let asked = waiting
        waiting = []
        asked.forEach { $0.resume(returning: text) }
    }

    /// A build run from Xcode has its alerts sent through Apple's sandbox.
    private static var sandbox: Bool {
        #if DEBUG
        true
        #else
        false
        #endif
    }
}

/// The app's delegate, for alerts: shown even with the app open, and opened on tap.
final class AppDelegate: NSObject, UIApplicationDelegate, UNUserNotificationCenterDelegate {
    func application(
        _ application: UIApplication,
        didFinishLaunchingWithOptions launchOptions: [UIApplication.LaunchOptionsKey: Any]? = nil
    ) -> Bool {
        UNUserNotificationCenter.current().delegate = self
        Notifications.registerCategories()

        return true
    }

    func application(
        _ application: UIApplication,
        didRegisterForRemoteNotificationsWithDeviceToken deviceToken: Data
    ) {
        Push.received(deviceToken)
    }

    func application(
        _ application: UIApplication,
        didFailToRegisterForRemoteNotificationsWithError error: Error
    ) {
        Push.received(nil)
    }

    func userNotificationCenter(
        _ center: UNUserNotificationCenter,
        willPresent notification: UNNotification
    ) async -> UNNotificationPresentationOptions {
        [.banner, .list, .sound]
    }

    func userNotificationCenter(
        _ center: UNUserNotificationCenter,
        didReceive response: UNNotificationResponse
    ) async {
        let path = response.notification.request.content.userInfo["path"] as? String
        await MainActor.run {
            AppModel.shared.open(path: path)
        }
    }
}
