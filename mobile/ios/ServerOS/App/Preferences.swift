import Foundation

/// The app's settings. The lock ones are also in the Settings app (Settings.bundle), which writes
/// the same keys. None of these is a secret: the panel's address, and how the lock behaves.
enum Preferences {
    private static let store = UserDefaults.standard

    private enum Key {
        static let panel = "panel_url"
        static let lockEnabled = "lock_enabled"
        static let lockAfter = "lock_after"
        static let resetPanel = "reset_panel"
        static let offeredLock = "offered_lock"
    }

    static func registerDefaults() {
        store.register(defaults: [
            Key.lockEnabled: false,
            Key.lockAfter: 300,
            Key.resetPanel: false,
            Key.offeredLock: false,
        ])
    }

    static var panelURL: URL? {
        get { store.string(forKey: Key.panel).flatMap(URL.init(string:)) }
        set { store.set(newValue?.absoluteString, forKey: Key.panel) }
    }

    static var lockEnabled: Bool {
        get { store.bool(forKey: Key.lockEnabled) }
        set { store.set(newValue, forKey: Key.lockEnabled) }
    }

    /// Seconds away before the app locks again: 0, 60, 300, 900 or 3600.
    static var lockAfter: TimeInterval {
        TimeInterval(store.integer(forKey: Key.lockAfter))
    }

    static var lockFooter: String {
        switch Int(lockAfter) {
        case 0: return "Locks as soon as you leave"
        case 60: return "Locks after 1 minute away"
        case 3600: return "Locks after an hour away"
        default: return "Locks after \(Int(lockAfter) / 60) minutes away"
        }
    }

    static var offeredLock: Bool {
        get { store.bool(forKey: Key.offeredLock) }
        set { store.set(newValue, forKey: Key.offeredLock) }
    }

    /// "Choose another panel" in the Settings app: true once, then cleared.
    static func takeResetRequest() -> Bool {
        guard store.bool(forKey: Key.resetPanel) else {
            return false
        }
        store.set(false, forKey: Key.resetPanel)

        return true
    }

    /// The panel the first-run screen suggests (SERVEROS_DEFAULT_PANEL in Config).
    static var defaultPanel: String {
        let value = Bundle.main.object(forInfoDictionaryKey: "ServerOSDefaultPanel") as? String

        return value?.isEmpty == false ? value! : "https://cloud.serveros.com"
    }
}

extension Bundle {
    var shortVersion: String {
        object(forInfoDictionaryKey: "CFBundleShortVersionString") as? String ?? "0"
    }
}
