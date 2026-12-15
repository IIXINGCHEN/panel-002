import UIKit
import UserNotifications

/// Alerts on the phone. A real push (APNs, once the paid developer account is set up) and the test
/// alerts from Settings › Profile are shown and opened the same way: a locked phone shows only the
/// title, and a tap opens the page in `path`, on the panel this app is signed in to.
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

    /// Asks the first time, in context: when someone sends their first test.
    private static func allowed(_ center: UNUserNotificationCenter) async -> Bool {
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
