import SwiftUI
import WebKit
import WidgetKit

/// Which panel the app opens, whether it's locked, and when to lock it again.
@MainActor
final class AppModel: ObservableObject {
    /// One for the app: the alert delegate opens pages through it too.
    static let shared = AppModel()

    @Published private(set) var panel: URL?
    @Published private(set) var locked: Bool
    /// The cover over the panel while the app is in the switcher or the background.
    @Published private(set) var covered = false
    /// Asks once, after the first page past sign-in, whether to lock with Face ID.
    @Published var offerLock = false
    /// A page an alert asked to open, waiting for the lock to lift.
    @Published var pendingPage: URL?

    private var backgroundedAt: Date?
    private var authenticating = false
    private var signedIn = false

    init() {
        Preferences.registerDefaults()
        if Preferences.takeResetRequest() {
            Preferences.panelURL = nil
            WidgetSignIn.forget()
        }

        let panel = Preferences.panelURL
        self.panel = panel
        locked = panel != nil && Preferences.lockEnabled && Biometrics.canUnlock
    }

    func choose(panel url: URL) {
        Preferences.panelURL = url
        withAnimation(.smooth(duration: 0.4)) {
            panel = url
        }
    }

    /// Back to the first-run screen, signed out of the panel on this phone.
    func forgetPanel() {
        WKWebsiteDataStore.default().removeData(
            ofTypes: WKWebsiteDataStore.allWebsiteDataTypes(),
            modifiedSince: .distantPast
        ) {}
        leavePanel()
    }

    /// Back to the first-run screen from the sign-in page, where nobody is signed in to sign out.
    func leavePanel() {
        Preferences.panelURL = nil
        WidgetSignIn.forget()
        signedIn = false
        withAnimation(.smooth(duration: 0.4)) {
            panel = nil
            locked = false
        }
    }

    /// The system's own Face ID, Touch ID or passcode prompt.
    func authenticate(reason: String) async -> Bool {
        authenticating = true
        defer { authenticating = false }

        return await Biometrics.unlock(reason: reason)
    }

    /// Signing in with the phone's browser. Its sheet makes the app inactive, which is no reason to cover it.
    func browserSignIn(_ start: URL, on panel: URL) async -> URL? {
        authenticating = true
        defer { authenticating = false }

        return await BrowserSignIn.shared.run(start, on: panel)
    }

    /// A tapped alert's page. Only a path on the panel this app is signed in to opens; it waits for
    /// the lock if there is one.
    func open(path: String?) {
        guard let path, let panel, let page = PanelAddress.page(path, on: panel) else {
            return
        }
        pendingPage = page
    }

    /// A tapped widget. They link to serveros://open; nothing else can send the app one, as the phone
    /// doesn't know that kind of link as ours.
    func open(link: URL) {
        guard link.scheme == "serveros", link.host == "open",
              let path = URLComponents(url: link, resolvingAgainstBaseURL: false)?.queryItems?.first(where: { $0.name == "path" })?.value
        else {
            return
        }
        open(path: path)
    }

    func unlock() {
        withAnimation(.smooth(duration: 0.55)) {
            locked = false
        }
    }

    func enableLock() async {
        if await authenticate(reason: "Turn on \(Biometrics.name) for ServerOS") {
            Preferences.lockEnabled = true
            UINotificationFeedbackGenerator().notificationOccurred(.success)
        }
        offerLock = false
    }

    func scenePhaseChanged(_ phase: ScenePhase) {
        switch phase {
        case .active:
            if Preferences.takeResetRequest() {
                forgetPanel()
            }
            if let since = backgroundedAt, shouldLock(after: Date().timeIntervalSince(since)) {
                locked = true
                // The page behind the lock shouldn't keep the keyboard, or what's typed on it.
                UIApplication.shared.sendAction(#selector(UIResponder.resignFirstResponder), to: nil, from: nil, for: nil)
            }
            backgroundedAt = nil
            covered = false
            Notifications.clearBadge()
        case .inactive:
            // The Face ID prompt makes the app inactive too; that's no reason to cover it.
            if !locked && !authenticating && panel != nil {
                covered = true
            }
        case .background:
            if !locked && panel != nil {
                covered = true
            }
            if backgroundedAt == nil {
                backgroundedAt = Date()
            }
            // Back on the home screen, the widgets show what you just saw.
            WidgetCenter.shared.reloadAllTimelines()
        @unknown default:
            break
        }
    }

    private func shouldLock(after away: TimeInterval) -> Bool {
        panel != nil && !locked && Preferences.lockEnabled && Biometrics.canUnlock && away >= Preferences.lockAfter
    }

    /// Every page the panel shows, including the ones Inertia opens without a reload.
    func pageChanged(_ url: URL) {
        guard let panel, PanelAddress.sameOrigin(url, panel), !Self.isSignInPage(url), !signedIn else {
            return
        }
        signedIn = true

        guard !Preferences.offeredLock, !Preferences.lockEnabled, Biometrics.canUnlock else {
            return
        }
        Preferences.offeredLock = true
        Task {
            try? await Task.sleep(for: .milliseconds(900))
            offerLock = true
        }
    }

    private static let signInPaths = [
        "/login", "/register", "/forgot-password", "/reset-password", "/two-factor-challenge",
        "/user/confirm-password", "/email/verify", "/install", "/sso", "/auth", "/app", "/invitations", "/__dev",
    ]

    private static let guestPaths = ["/login", "/register", "/forgot-password", "/reset-password", "/two-factor-challenge", "/sso"]

    /// A page only someone who isn't signed in sees. The app puts its Back button over these.
    static func isGuestPage(_ url: URL) -> Bool {
        guestPaths.contains { url.path == $0 || url.path.hasPrefix($0 + "/") }
    }

    static func isSignInPage(_ url: URL) -> Bool {
        let path = url.path.isEmpty ? "/" : url.path

        return path == "/" || signInPaths.contains { path == $0 || path.hasPrefix($0 + "/") }
    }
}
