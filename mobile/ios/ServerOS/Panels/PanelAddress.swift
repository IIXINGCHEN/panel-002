import Foundation

/// Turning what someone types into a panel address, and telling the panel's own pages apart from
/// everywhere else.
enum PanelAddress {
    enum Problem: Error {
        case empty
        case invalid
        case insecure

        var message: String {
            switch self {
            case .empty: return "Type your panel’s address."
            case .invalid: return "That doesn’t look like a web address."
            case .insecure: return "Use an https:// address. Plain http only works for a panel on your own network."
            }
        }
    }

    static let cloud = URL(string: "https://cloud.serveros.com/")!

    static func parse(_ text: String) -> Result<URL, Problem> {
        var raw = text.trimmingCharacters(in: .whitespacesAndNewlines)
        guard !raw.isEmpty else {
            return .failure(.empty)
        }
        if !raw.contains("://") {
            raw = "https://" + raw
        }

        guard var parts = URLComponents(string: raw),
              let scheme = parts.scheme?.lowercased(),
              let host = parts.host?.lowercased(),
              !host.isEmpty,
              scheme == "https" || scheme == "http"
        else {
            return .failure(.invalid)
        }
        if scheme == "http" && !isLocal(host) {
            return .failure(.insecure)
        }

        parts.scheme = scheme
        parts.host = host
        parts.path = "/"
        parts.query = nil
        parts.fragment = nil
        parts.user = nil
        parts.password = nil

        guard let url = parts.url else {
            return .failure(.invalid)
        }

        return .success(url)
    }

    /// Plain http is only for a panel on your own network: a private address, localhost, .local or .test.
    static func isLocal(_ host: String) -> Bool {
        if host == "localhost" || host.hasSuffix(".local") || host.hasSuffix(".test") {
            return true
        }

        let pieces = host.split(separator: ".")
        let octets = pieces.compactMap { Int($0) }
        guard pieces.count == 4, octets.count == 4 else {
            return false
        }

        switch (octets[0], octets[1]) {
        case (10, _), (127, _), (192, 168), (172, 16...31):
            return true
        default:
            return false
        }
    }

    /// serveros.com's front page, where the dashboard's logo leads on ServerOS Cloud, and its sign-in
    /// page. In the app both mean the panel itself. Only those, and only on Cloud: anything else is a
    /// site someone meant to open.
    static func isCloudDoor(_ url: URL, from panel: URL) -> Bool {
        sameOrigin(panel, cloud)
            && ["serveros.com", "www.serveros.com"].contains(url.host?.lowercased())
            && ["", "/", "/login"].contains(url.path)
    }

    static func port(_ url: URL) -> Int {
        url.port ?? (url.scheme?.lowercased() == "http" ? 80 : 443)
    }

    static func sameOrigin(_ a: URL, _ b: URL) -> Bool {
        a.scheme?.lowercased() == b.scheme?.lowercased()
            && a.host?.lowercased() == b.host?.lowercased()
            && port(a) == port(b)
    }

    /// A page on the panel from a path an alert or the panel sent: it has to start with one slash,
    /// and still be on the same panel once resolved. Anything else is dropped.
    static func page(_ path: String, on panel: URL) -> URL? {
        guard path.hasPrefix("/"), !path.hasPrefix("//"), !path.contains("\\"), path.count <= 2048,
              let url = URL(string: path, relativeTo: panel)?.absoluteURL,
              sameOrigin(url, panel)
        else {
            return nil
        }

        return url
    }

    /// The address as people say it: the host, and the port when there is one.
    static func label(_ url: URL) -> String {
        guard let host = url.host else {
            return url.absoluteString
        }

        return url.port.map { "\(host):\($0)" } ?? host
    }
}
