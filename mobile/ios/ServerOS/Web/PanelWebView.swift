import SwiftUI
import WebKit

/// Load state for the panel's web view: whether the first page is in, and why it failed if it did.
@MainActor
final class PanelWebState: ObservableObject {
    let panel: URL
    @Published var loaded = false
    @Published var failure: String?
    @Published var edges = PageEdges()
    @Published private var guest = false
    /// Nobody is signed in on this page, or it isn't a panel, so it gets a way back (SignInBar).
    var needsBack: Bool { guest || (!edges.panel && isNew) }
    /// Nobody has signed in to it on this phone, so it may not be a panel at all.
    var isNew: Bool { WidgetKey.load()?.panel != panel }
    weak var webView: WKWebView?
    /// The page that signs the app in, once the browser has handed the sign-in over.
    private(set) var signingIn: URL?

    init(panel: URL) {
        self.panel = panel
    }

    /// Whether the widgets' key was asked for since someone last signed in.
    private var widgetsAsked = false

    /// Each sign-in, and each start of the app that's signed in already, sees to the widgets' key.
    func pageChanged(_ url: URL) {
        guard PanelAddress.sameOrigin(url, panel) else {
            return
        }
        guest = AppModel.isGuestPage(url)
        if AppModel.isSignInPage(url) {
            widgetsAsked = false
        } else if !widgetsAsked {
            widgetsAsked = true
            Task { await WidgetSignIn.start(webView, panel: panel) }
        }
    }

    /// Google, GitHub, a passkey or SSO: signs in with the phone's browser, then carries on here.
    func signIn(from start: URL) {
        Task {
            guard let page = await AppModel.shared.browserSignIn(start, on: panel) else {
                return
            }
            signingIn = page
            open(page)
        }
    }

    func open(_ page: URL) {
        webView?.load(URLRequest(url: page))
    }

    /// From the sign-in page to the first screen, where you pick a panel; from the pages after it, one page back.
    func back() {
        if let web = webView, web.url?.path != "/login", web.canGoBack {
            web.goBack()
        } else if webView?.url?.path == "/login" {
            AppModel.shared.leavePanel()
        } else {
            AppModel.shared.forgetPanel()
        }
    }

    func retry() {
        failure = nil
        guard let web = webView else {
            return
        }
        if web.url == nil {
            web.load(URLRequest(url: panel))
        } else {
            web.reload()
        }
    }
}

/// The panel in a WKWebView. The panel's phone layout runs edge to edge and pads itself for the
/// notch and the home indicator; other pages sit between them (PageEdges). Swipe from the edge to
/// go back, as in Safari.
struct PanelWebView: UIViewRepresentable {
    @ObservedObject var state: PanelWebState
    var onPage: (URL) -> Void

    func makeCoordinator() -> PanelWebCoordinator {
        PanelWebCoordinator(state: state, onPage: onPage)
    }

    func makeUIView(context: Context) -> WKWebView {
        let config = WKWebViewConfiguration()
        config.websiteDataStore = .default()
        config.applicationNameForUserAgent = "ServerOSApp/\(Bundle.main.shortVersion)"
        config.allowsInlineMediaPlayback = true
        config.preferences.javaScriptCanOpenWindowsAutomatically = false
        config.userContentController.add(context.coordinator, contentWorld: .page, name: Bridge.name)
        config.userContentController.add(context.coordinator, contentWorld: .defaultClient, name: PageEdges.name)
        config.userContentController.addUserScript(WKUserScript(
            source: PageEdges.script,
            injectionTime: .atDocumentEnd,
            forMainFrameOnly: true,
            in: .defaultClient
        ))

        let web = WKWebView(frame: .zero, configuration: config)
        web.isOpaque = false
        web.backgroundColor = Brand.uiInk
        web.scrollView.backgroundColor = .clear
        web.scrollView.contentInsetAdjustmentBehavior = .never
        // The panel's pages scroll inside themselves; the page as a whole shouldn't rubber-band.
        web.scrollView.bounces = false
        web.allowsBackForwardNavigationGestures = true
        web.allowsLinkPreview = false
        #if DEBUG
        // Safari > Develop on the Mac can inspect it.
        web.isInspectable = true
        #endif
        web.scrollView.delegate = context.coordinator
        web.navigationDelegate = context.coordinator
        web.uiDelegate = context.coordinator
        context.coordinator.watch(web)

        state.webView = web
        web.load(URLRequest(url: state.panel))

        return web
    }

    func updateUIView(_ web: WKWebView, context: Context) {}

    static func dismantleUIView(_ web: WKWebView, coordinator: PanelWebCoordinator) {
        web.configuration.userContentController.removeScriptMessageHandler(forName: Bridge.name, contentWorld: .page)
        web.configuration.userContentController.removeScriptMessageHandler(forName: PageEdges.name, contentWorld: .defaultClient)
    }
}

@MainActor
final class PanelWebCoordinator: NSObject, WKNavigationDelegate, WKUIDelegate, WKScriptMessageHandler, WKDownloadDelegate, UIScrollViewDelegate {
    private let state: PanelWebState
    private let onPage: (URL) -> Void
    private var urlWatch: NSKeyValueObservation?
    private var downloads: [ObjectIdentifier: URL] = [:]

    init(state: PanelWebState, onPage: @escaping (URL) -> Void) {
        self.state = state
        self.onPage = onPage
    }

    /// Inertia changes pages without a reload, so the URL is watched rather than page loads.
    func watch(_ web: WKWebView) {
        urlWatch = web.observe(\.url, options: [.new]) { [weak self] web, _ in
            Task { @MainActor in
                if let url = web.url {
                    self?.onPage(url)
                }
            }
        }
    }

    // MARK: Staying still

    /// The phone layout is exactly as tall as the screen and scrolls inside itself. iOS still pushes
    /// the whole page up for a moment when the keyboard comes, so it's put straight back.
    func scrollViewDidScroll(_ scrollView: UIScrollView) {
        if state.edges.full && scrollView.contentOffset != .zero {
            scrollView.contentOffset = .zero
        }
    }

    // MARK: The bridge

    func userContentController(_ controller: WKUserContentController, didReceive message: WKScriptMessage) {
        if message.name == PageEdges.name {
            if let edges = (message.body as? String).flatMap(PageEdges.init(message:)) {
                state.edges = edges
            }
            return
        }
        guard Bridge.accepts(message, from: state.panel) else {
            return
        }
        Bridge.handle(message, panel: state.panel)
    }

    // MARK: Where pages may go

    func webView(_ webView: WKWebView, decidePolicyFor action: WKNavigationAction) async -> WKNavigationActionPolicy {
        if action.shouldPerformDownload {
            return .download
        }
        guard let url = action.request.url, let scheme = url.scheme?.lowercased() else {
            return .cancel
        }
        if ["about", "blob", "data"].contains(scheme) {
            return .allow
        }

        // Frames inside the panel load as they would in a browser; they never get the bridge.
        if let frame = action.targetFrame, !frame.isMainFrame {
            return .allow
        }

        if PanelAddress.sameOrigin(url, state.panel) {
            if BrowserSignIn.starts(url) {
                state.signIn(from: url)
                return .cancel
            }
            // Only the sign-in this app just did: a link here would sign someone in as whoever made it.
            if BrowserSignIn.finishes(url) && url != state.signingIn {
                return .cancel
            }
            if action.targetFrame == nil {
                // A link meant for a new tab, on the panel itself: open it here.
                webView.load(action.request)
                return .cancel
            }
            return .allow
        }

        // The logo, or the website's sign-in page: back to the panel rather than out to the website.
        if PanelAddress.isCloudDoor(url, from: state.panel) {
            state.open(state.panel)
            return .cancel
        }

        // The address someone typed only forwards to another site. There's nothing to go back to, so say so.
        if !state.loaded, state.isNew {
            state.failure = "\(PanelAddress.label(state.panel)) sends you to \(PanelAddress.label(url)). If that’s your panel, use that address."
            return .cancel
        }

        // Anywhere else opens outside the panel, without the bridge.
        Outside.open(url)
        return .cancel
    }

    func webView(_ webView: WKWebView, decidePolicyFor response: WKNavigationResponse) async -> WKNavigationResponsePolicy {
        response.canShowMIMEType ? .allow : .download
    }

    func webView(_ webView: WKWebView, createWebViewWith configuration: WKWebViewConfiguration, for action: WKNavigationAction, windowFeatures: WKWindowFeatures) -> WKWebView? {
        if let url = action.request.url {
            if PanelAddress.sameOrigin(url, state.panel) {
                webView.load(action.request)
            } else {
                Outside.open(url)
            }
        }

        return nil
    }

    // MARK: Loading

    func webView(_ webView: WKWebView, didFinish navigation: WKNavigation!) {
        state.loaded = true
        state.failure = nil
    }

    func webView(_ webView: WKWebView, didFailProvisionalNavigation navigation: WKNavigation!, withError error: Error) {
        failed(error)
    }

    func webView(_ webView: WKWebView, didFail navigation: WKNavigation!, withError error: Error) {
        failed(error)
    }

    private func failed(_ error: Error) {
        let error = error as NSError
        // A load we cancelled ourselves (a link sent outside) or one that became a download.
        if error.domain == NSURLErrorDomain && error.code == NSURLErrorCancelled {
            return
        }
        if error.domain == "WebKitErrorDomain" && error.code == 102 {
            return
        }
        state.failure = "\(PanelAddress.label(state.panel)) didn’t answer. \(error.localizedDescription)"
    }

    func webViewWebContentProcessDidTerminate(_ webView: WKWebView) {
        // iOS reclaimed the page's memory in the background: load it again behind the scenes.
        webView.reload()
    }

    // MARK: The panel's alert and confirm dialogs, as native alerts

    func webView(_ webView: WKWebView, runJavaScriptAlertPanelWithMessage message: String, initiatedByFrame frame: WKFrameInfo) async {
        await Outside.alert(message)
    }

    func webView(_ webView: WKWebView, runJavaScriptConfirmPanelWithMessage message: String, initiatedByFrame frame: WKFrameInfo) async -> Bool {
        await Outside.confirm(message)
    }

    // MARK: Downloads, handed to the share sheet

    func webView(_ webView: WKWebView, navigationAction: WKNavigationAction, didBecome download: WKDownload) {
        download.delegate = self
    }

    func webView(_ webView: WKWebView, navigationResponse: WKNavigationResponse, didBecome download: WKDownload) {
        download.delegate = self
    }

    func download(_ download: WKDownload, decideDestinationUsing response: URLResponse, suggestedFilename: String) async -> URL? {
        let folder = FileManager.default.temporaryDirectory.appendingPathComponent(UUID().uuidString, isDirectory: true)
        try? FileManager.default.createDirectory(at: folder, withIntermediateDirectories: true)
        let file = folder.appendingPathComponent(suggestedFilename.isEmpty ? "download" : suggestedFilename)
        downloads[ObjectIdentifier(download)] = file

        return file
    }

    func downloadDidFinish(_ download: WKDownload) {
        guard let file = downloads.removeValue(forKey: ObjectIdentifier(download)) else {
            return
        }
        Outside.share(file)
    }

    func download(_ download: WKDownload, didFailWithError error: Error, resumeData: Data?) {
        downloads.removeValue(forKey: ObjectIdentifier(download))
    }
}
