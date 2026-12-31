import Foundation
import Security

/// What the widgets read the panel with: its address, and the key it gave this phone. The app puts it
/// here (WidgetSignIn.swift) and the widgets take it out. The key only reads what they draw, and stops
/// working when this phone is signed out.
struct WidgetKey: Codable, Equatable {
    var panel: URL
    /// None on a panel from before widgets.
    var key: String?

    /// The keychain the app and its widgets share (Config/*.entitlements).
    private static let shared = Bundle.main.object(forInfoDictionaryKey: "ServerOSShared") as? String ?? ""

    private static var item: [CFString: Any] {
        [
            kSecClass: kSecClassGenericPassword,
            kSecAttrService: "widgets",
            kSecAttrAccount: "panel",
            kSecAttrAccessGroup: shared,
        ]
    }

    static func load() -> WidgetKey? {
        var query = item
        query[kSecReturnData] = true
        var found: CFTypeRef?
        guard SecItemCopyMatching(query as CFDictionary, &found) == errSecSuccess, let data = found as? Data else {
            return nil
        }

        return try? JSONDecoder().decode(WidgetKey.self, from: data)
    }

    func save() {
        guard let data = try? JSONEncoder().encode(self) else {
            return
        }
        Self.forget()
        var new = Self.item
        new[kSecValueData] = data
        // Widgets are drawn while the phone is locked. It never leaves this phone, not even in a backup.
        new[kSecAttrAccessible] = kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly
        SecItemAdd(new as CFDictionary, nil)
    }

    static func forget() {
        SecItemDelete(item as CFDictionary)
    }
}
