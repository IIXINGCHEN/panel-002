import SwiftUI

/// The panel, with the loading screen until its first page is in, and the offline screen
/// when it can't be reached.
struct PanelScreen: View {
    @EnvironmentObject private var model: AppModel
    @StateObject private var web: PanelWebState

    init(panel: URL) {
        _web = StateObject(wrappedValue: PanelWebState(panel: panel))
    }

    var body: some View {
        ZStack {
            VStack(spacing: 0) {
                web.edges.top
                web.edges.bottom
            }
            .ignoresSafeArea()
            .opacity(web.loaded ? 1 : 0)

            // The phone layout gets shorter for the keyboard, so nothing is pushed off the top. Other
            // pages scroll themselves out of its way.
            PanelWebView(state: web) { url in
                model.pageChanged(url)
                web.pageChanged(url)
            }
            .ignoresSafeArea(web.edges.full ? .container : .keyboard)
            .padding(.top, web.needsBack ? SignInBar.height : 0)
            .opacity(web.loaded ? 1 : 0)
            .overlay(alignment: .top) {
                if web.needsBack && web.loaded {
                    SignInBar(colour: web.edges.topText, back: web.back)
                }
            }

            if !web.loaded && web.failure == nil {
                LoadingView()
                    .transition(.opacity)
            }

            if let failure = web.failure {
                OfflineView(detail: failure, retry: web.retry) {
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

/// Over the pages for signing in. Without it, someone who signed out could only sign in to the same panel again.
struct SignInBar: View {
    static let height: CGFloat = 44

    let colour: Color
    let back: () -> Void

    var body: some View {
        Button {
            UISelectionFeedbackGenerator().selectionChanged()
            back()
        } label: {
            HStack(spacing: 5) {
                Image(systemName: "chevron.left")
                    .font(.system(size: 17, weight: .semibold))
                Text("Back")
                    .font(.text(17))
            }
            .padding(.horizontal, 14)
            .frame(height: Self.height)
            .contentShape(Rectangle())
        }
        .buttonStyle(.plain)
        .foregroundStyle(colour)
        .frame(maxWidth: .infinity, alignment: .leading)
        .dynamicTypeSize(...DynamicTypeSize.xLarge)
    }
}

/// The symbol where the launch screen had it, so opening the app is one still picture until the
/// panel arrives.
struct LoadingView: View {
    var body: some View {
        ZStack {
            Brand.ink.ignoresSafeArea()
            Image("Logo")
                .renderingMode(.template)
                .resizable()
                .scaledToFit()
                .frame(width: 36, height: 41)
                .foregroundStyle(.white)
            ProgressView()
                .tint(Brand.periwinkle)
                .offset(y: 64)
        }
        .statusBarHidden()
        .accessibilityLabel("Loading your panel")
    }
}

struct OfflineView: View {
    let detail: String
    let retry: () -> Void
    let choose: () -> Void

    var body: some View {
        ZStack {
            Brand.ink.ignoresSafeArea()

            VStack(spacing: 0) {
                Murphy(mood: .searching)
                    .frame(maxWidth: 170)
                Text("Can’t reach your panel")
                    .heading(28)
                    .padding(.top, 20)
                Text(detail)
                    .font(.text(16))
                    .foregroundStyle(Brand.periwinkle)
                    .multilineTextAlignment(.center)
                    .padding(.top, 10)
                Button("Try again", action: retry)
                    .buttonStyle(PrimaryButtonStyle())
                    .padding(.top, 28)
                Button("Choose another panel", action: choose)
                    .buttonStyle(SecondaryButtonStyle())
                    .padding(.top, 12)
            }
            .frame(maxWidth: 440)
            .padding(.horizontal, 24)
            .foregroundStyle(.white)
        }
        .statusBarHidden()
        .dynamicTypeSize(...DynamicTypeSize.accessibility1)
    }
}
