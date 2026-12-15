import SwiftUI

/// The panel, with the navy loading screen until its first page is in, and the offline screen
/// when it can't be reached.
struct PanelScreen: View {
    @EnvironmentObject private var model: AppModel
    @StateObject private var web: PanelWebState

    init(panel: URL) {
        _web = StateObject(wrappedValue: PanelWebState(panel: panel))
    }

    var body: some View {
        ZStack {
            PanelWebView(state: web) { url in
                model.pageChanged(url)
            }
            .ignoresSafeArea()
            .opacity(web.loaded ? 1 : 0)

            if !web.loaded && web.failure == nil {
                LoadingView()
                    .transition(.opacity)
            }

            if let failure = web.failure {
                OfflineView(panel: web.panel, detail: failure, retry: web.retry) {
                    model.forgetPanel()
                }
                .transition(.opacity)
            }
        }
        .animation(.easeOut(duration: 0.25), value: web.loaded)
        .animation(.easeOut(duration: 0.2), value: web.failure)
        .onAppear(perform: openPending)
        .onChange(of: model.pendingPage) { _, _ in openPending() }
        .onChange(of: model.locked) { _, _ in openPending() }
    }

    /// The page a tapped alert asked for, once the lock has lifted.
    private func openPending() {
        guard !model.locked, let page = model.pendingPage else {
            return
        }
        model.pendingPage = nil
        web.open(page)
    }
}

/// The mark where the launch screen had it, so opening the app is one still picture until the panel arrives.
struct LoadingView: View {
    var body: some View {
        ZStack {
            Brand.navy.ignoresSafeArea()
            Image("Logo")
                .renderingMode(.template)
                .resizable()
                .scaledToFit()
                .frame(width: 36, height: 41)
                .foregroundStyle(Brand.ink)
            ProgressView()
                .tint(Brand.periwinkle)
                .offset(y: 64)
        }
        .statusBarHidden()
        .accessibilityLabel("Loading your panel")
    }
}

struct OfflineView: View {
    let panel: URL
    let detail: String
    let retry: () -> Void
    let choose: () -> Void

    var body: some View {
        ZStack {
            Brand.navy.ignoresSafeArea()

            VStack(spacing: 0) {
                Image(systemName: "wifi.slash")
                    .font(.system(size: 40, weight: .light))
                    .foregroundStyle(Brand.periwinkle)
                    .accessibilityHidden(true)
                Text("Can’t reach your panel")
                    .font(.system(size: 22, weight: .semibold))
                    .padding(.top, 18)
                Text("\(PanelAddress.label(panel)) didn’t answer. \(detail)")
                    .font(.system(size: 15))
                    .foregroundStyle(Brand.muted)
                    .multilineTextAlignment(.center)
                    .padding(.top, 8)
                Button("Try again", action: retry)
                    .buttonStyle(RoyalButtonStyle())
                    .padding(.top, 28)
                Button("Choose another panel", action: choose)
                    .font(.system(size: 15, weight: .medium))
                    .foregroundStyle(Brand.periwinkle)
                    .padding(.top, 18)
            }
            .padding(.horizontal, 28)
            .foregroundStyle(Brand.ink)
        }
        .statusBarHidden()
    }
}
