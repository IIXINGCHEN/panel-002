import SwiftUI

@main
struct ServerOSApp: App {
    @UIApplicationDelegateAdaptor(AppDelegate.self) private var delegate
    @StateObject private var model = AppModel.shared
    @Environment(\.scenePhase) private var scenePhase

    var body: some Scene {
        WindowGroup {
            RootView()
                .environmentObject(model)
                .onOpenURL { model.open(link: $0) }
                .onChange(of: scenePhase) { _, phase in
                    model.scenePhaseChanged(phase)
                }
        }
    }
}

/// The panel, the lock over it, and the cover the app switcher sees.
struct RootView: View {
    @EnvironmentObject private var model: AppModel

    var body: some View {
        ZStack {
            Brand.ink.ignoresSafeArea()

            if let panel = model.panel {
                // The panel keeps loading under the lock, so it's ready the moment you're in.
                // Not scaled under the lock: a scaled page loses the screen's edges, and would lay itself
                // out again as you unlock.
                PanelScreen(panel: panel)
                    .id(panel)
                    .opacity(model.locked ? 0 : 1)
                    .allowsHitTesting(!model.locked)
            } else {
                FirstRunView()
                    .transition(.opacity)
            }

            if model.panel != nil && model.locked {
                LockView()
                    .ignoresSafeArea(.keyboard)
                    .transition(.asymmetric(
                        insertion: .identity,
                        removal: .opacity.combined(with: .scale(scale: 1.05))
                    ))
                    .zIndex(2)
            }

            if model.covered {
                PrivacyCover()
                    .zIndex(3)
            }
        }
        .sheet(isPresented: $model.offerLock) {
            OfferLockSheet()
        }
    }
}
