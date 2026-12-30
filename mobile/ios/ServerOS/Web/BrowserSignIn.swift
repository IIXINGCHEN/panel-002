import AuthenticationServices
import CryptoKit
import UIKit

/// Signing in with Google, GitHub, a passkey or SSO. None of them work inside an app's web view, so
/// the panel's buttons for them lead to `/app/sign-in/…`, which opens here in the phone's browser.
///
/// The app keeps a secret and sends only its hash. The browser hands back a one-time code, and the
/// panel gives a session for the code and the secret together (AppSignInController on the panel), so
/// a code that ends up anywhere else is worth nothing.
@MainActor
final class BrowserSignIn: NSObject, ASWebAuthenticationPresentationContextProviding {
    static let shared = BrowserSignIn()

    /// The address the panel sends the code to. iOS only hands it to the sheet that asked, so it isn't
    /// registered in Info.plist and no other app can take it.
    private static let scheme = "serveros"

    private var session: ASWebAuthenticationSession?

    static func starts(_ url: URL) -> Bool {
        url.path.hasPrefix("/app/sign-in/")
    }

    static func finishes(_ url: URL) -> Bool {
        url.path == "/app/open"
    }

    /// The page that signs the app in, or nil if they closed the browser or something went wrong.
    func run(_ start: URL, on panel: URL) async -> URL? {
        guard session == nil, let secret = Self.secret(),
              let page = Self.url(start.path, ["challenge": Self.challenge(secret)], on: panel)
        else {
            return nil
        }
        defer { session = nil }

        let back: URL? = await withCheckedContinuation { done in
            let session = ASWebAuthenticationSession(url: page, callbackURLScheme: Self.scheme) { url, _ in
                done.resume(returning: url)
            }
            session.presentationContextProvider = self
            self.session = session
            // It calls back when it can't start, too.
            session.start()
        }

        guard let back, back.host == "signed-in",
              let code = URLComponents(url: back, resolvingAgainstBaseURL: false)?.queryItems?.first(where: { $0.name == "code" })?.value,
              !code.isEmpty
        else {
            return nil
        }

        return Self.url("/app/open", ["code": code, "verifier": secret], on: panel)
    }

    func presentationAnchor(for session: ASWebAuthenticationSession) -> ASPresentationAnchor {
        let scenes = UIApplication.shared.connectedScenes.compactMap { $0 as? UIWindowScene }

        return scenes.compactMap(\.keyWindow).first ?? ASPresentationAnchor()
    }

    private static func url(_ path: String, _ query: [String: String], on panel: URL) -> URL? {
        guard var parts = URLComponents(url: panel, resolvingAgainstBaseURL: false) else {
            return nil
        }
        parts.path = path
        parts.queryItems = query.map { URLQueryItem(name: $0.key, value: $0.value) }

        return parts.url
    }

    private static func secret() -> String? {
        var bytes = [UInt8](repeating: 0, count: 32)
        guard SecRandomCopyBytes(kSecRandomDefault, bytes.count, &bytes) == errSecSuccess else {
            return nil
        }

        return text(Data(bytes))
    }

    private static func challenge(_ secret: String) -> String {
        text(Data(SHA256.hash(data: Data(secret.utf8))))
    }

    private static func text(_ data: Data) -> String {
        data.base64EncodedString()
            .replacingOccurrences(of: "+", with: "-")
            .replacingOccurrences(of: "/", with: "_")
            .replacingOccurrences(of: "=", with: "")
    }
}
