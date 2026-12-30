import SwiftUI

/// The lock screen: Murphy asleep. It asks for Face ID by itself as soon as the app is in front,
/// with the button there if you cancel. He wakes up for the check, smiles when it's you, and the
/// lock lifts away into the panel.
struct LockView: View {
    @EnvironmentObject private var model: AppModel
    @Environment(\.scenePhase) private var scenePhase
    @Environment(\.verticalSizeClass) private var height
    @State private var phase: Phase = .waiting
    @State private var asked = false

    private enum Phase {
        case waiting, checking, done
    }

    private var mood: Murphy.Mood {
        switch phase {
        case .waiting: return .asleep
        case .checking: return .calm
        case .done: return .happy
        }
    }

    var body: some View {
        ZStack {
            Brand.ink.ignoresSafeArea()

            VStack(spacing: 0) {
                Wordmark()
                    .frame(height: 44)
                    .padding(.top, 4)

                Spacer(minLength: 0)
                MurphyStage(mood: mood, width: height == .compact ? 90 : 230, glow: phase == .waiting ? 0.55 : 1)
                    .animation(.easeOut(duration: 0.5), value: phase)
                Spacer(minLength: 0)

                Text("ServerOS is locked")
                    .heading(30)
                Text(model.panel.map(PanelAddress.label) ?? "")
                    .font(.text(16))
                    .foregroundStyle(Brand.periwinkle)
                    .lineLimit(1)
                    .truncationMode(.middle)
                    .padding(.top, 8)
                    .padding(.bottom, 28)

                Button {
                    Task { await unlock() }
                } label: {
                    Label("Unlock with \(Biometrics.name)", systemImage: Biometrics.symbol)
                }
                .buttonStyle(PrimaryButtonStyle())
                .disabled(phase != .waiting)

                Button("Choose another panel") {
                    model.forgetPanel()
                }
                .buttonStyle(SecondaryButtonStyle())
                .padding(.top, 12)
            }
            .frame(maxWidth: 440)
            .padding(.horizontal, 24)
            .padding(.bottom, 12)
        }
        .foregroundStyle(.white)
        .statusBarHidden()
        .dynamicTypeSize(...DynamicTypeSize.accessibility1)
        .task(id: scenePhase) {
            // The real system prompt, straight away, once the app is in front.
            guard scenePhase == .active, !asked else {
                return
            }
            asked = true
            try? await Task.sleep(for: .milliseconds(250))
            await unlock()
        }
    }

    private func unlock() async {
        guard phase == .waiting else {
            return
        }
        phase = .checking

        if await model.authenticate(reason: "Unlock ServerOS") {
            UINotificationFeedbackGenerator().notificationOccurred(.success)
            withAnimation(.snappy) {
                phase = .done
            }
            try? await Task.sleep(for: .milliseconds(520))
            model.unlock()
        } else {
            phase = .waiting
        }
    }
}

/// What the app switcher sees while ServerOS is in the background: our name, never the panel.
struct PrivacyCover: View {
    var body: some View {
        ZStack {
            Brand.ink.ignoresSafeArea()
            Wordmark(height: 30)
        }
        .statusBarHidden()
        .accessibilityHidden(true)
    }
}

/// Asked once, after the first page past sign-in.
struct OfferLockSheet: View {
    @EnvironmentObject private var model: AppModel

    var body: some View {
        VStack(spacing: 0) {
            Murphy(mood: .asleep)
                .frame(width: 130)
                .padding(.top, 34)

            Text("Lock ServerOS with \(Biometrics.name)?")
                .heading(26)
                .padding(.top, 18)

            Text("ServerOS will ask for \(Biometrics.name) when you open it. \(Preferences.lockFooter). You can turn it off in Settings.")
                .font(.text(16))
                .foregroundStyle(Brand.periwinkle)
                .multilineTextAlignment(.center)
                .fixedSize(horizontal: false, vertical: true)
                .padding(.top, 10)

            Spacer(minLength: 20)

            Button("Use \(Biometrics.name)") {
                Task { await model.enableLock() }
            }
            .buttonStyle(PrimaryButtonStyle())

            Button("Not now") {
                model.offerLock = false
            }
            .buttonStyle(SecondaryButtonStyle())
            .padding(.top, 12)
        }
        .padding(.horizontal, 24)
        .padding(.bottom, 12)
        .foregroundStyle(.white)
        .dynamicTypeSize(...DynamicTypeSize.accessibility1)
        .presentationDetents([.height(450)])
        .presentationDragIndicator(.visible)
        .presentationBackground(Brand.ink)
        .preferredColorScheme(.dark)
        .presentationCornerRadius(28)
    }
}
