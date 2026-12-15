import SwiftUI

/// The lock screen: on the sign-in navy, it asks for Face ID by itself as soon as the app is in
/// front, with the button there if you cancel. On success the glyph turns into a tick, the phone
/// taps, and the lock lifts away into the panel.
struct LockView: View {
    @EnvironmentObject private var model: AppModel
    @Environment(\.scenePhase) private var scenePhase
    @State private var phase: Phase = .waiting
    @State private var asked = false

    private enum Phase {
        case waiting, checking, done
    }

    var body: some View {
        ZStack(alignment: .bottom) {
            Brand.navy.ignoresSafeArea()

            VStack(spacing: 0) {
                Spacer(minLength: 0)
                PixelBand(fade: 4)
                    .frame(height: 140)
            }
            .ignoresSafeArea()

            VStack(spacing: 0) {
                BrandMark()
                    .padding(.top, 28)

                Spacer(minLength: 32)

                Text("Welcome back")
                    .font(.system(size: 26, weight: .semibold))
                    .tracking(-0.6)
                Text(model.panel.map(PanelAddress.label) ?? "")
                    .font(.system(size: 15))
                    .foregroundStyle(Brand.muted)
                    .padding(.top, 6)

                Image(systemName: phase == .done ? "checkmark.circle" : Biometrics.symbol)
                    .font(.system(size: 56, weight: .light))
                    .foregroundStyle(Brand.periwinkle)
                    .contentTransition(.symbolEffect(.replace))
                    .symbolEffect(.pulse, options: .repeating, isActive: phase == .waiting)
                    .frame(height: 72)
                    .padding(.top, 40)
                    .accessibilityHidden(true)

                Spacer(minLength: 32)

                Button {
                    Task { await unlock() }
                } label: {
                    Label("Unlock with \(Biometrics.name)", systemImage: Biometrics.symbol)
                }
                .buttonStyle(RoyalButtonStyle())
                .disabled(phase != .waiting)

                Button("Choose another panel") {
                    model.forgetPanel()
                }
                .font(.system(size: 15, weight: .medium))
                .foregroundStyle(Brand.periwinkle)
                .padding(.top, 18)

                Text(Preferences.lockFooter)
                    .font(.system(size: 13))
                    .foregroundStyle(Brand.muted)
                    .padding(.top, 12)
            }
            .padding(.horizontal, 28)
            .padding(.bottom, 136)
        }
        .foregroundStyle(Brand.ink)
        .statusBarHidden()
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
            try? await Task.sleep(for: .milliseconds(380))
            model.unlock()
        } else {
            phase = .waiting
        }
    }
}

/// What the app switcher sees while ServerOS is in the background: the mark on navy, never the panel.
struct PrivacyCover: View {
    var body: some View {
        ZStack {
            Brand.navy.ignoresSafeArea()
            VStack(spacing: 14) {
                Image("Logo")
                    .renderingMode(.template)
                    .resizable()
                    .scaledToFit()
                    .frame(width: 46, height: 52)
                Text("ServerOS")
                    .font(.system(size: 19, weight: .semibold))
                    .tracking(-0.57)
            }
            .foregroundStyle(Brand.ink)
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
            Image(systemName: Biometrics.symbol)
                .font(.system(size: 44, weight: .light))
                .foregroundStyle(Brand.periwinkle)
                .padding(.top, 36)
                .accessibilityHidden(true)

            Text("Lock ServerOS with \(Biometrics.name)?")
                .font(.system(size: 22, weight: .semibold))
                .multilineTextAlignment(.center)
                .padding(.top, 18)

            Text("ServerOS will ask for \(Biometrics.name) when you open it. \(Preferences.lockFooter). You can turn it off in Settings.")
                .font(.system(size: 15))
                .foregroundStyle(Brand.soft)
                .multilineTextAlignment(.center)
                .padding(.top, 8)

            Spacer(minLength: 20)

            Button("Use \(Biometrics.name)") {
                Task { await model.enableLock() }
            }
            .buttonStyle(RoyalButtonStyle())

            Button("Not now") {
                model.offerLock = false
            }
            .font(.system(size: 16, weight: .medium))
            .foregroundStyle(Brand.periwinkle)
            .padding(.top, 16)
        }
        .padding(.horizontal, 24)
        .padding(.bottom, 12)
        .foregroundStyle(Brand.ink)
        .presentationDetents([.height(400)])
        .presentationDragIndicator(.visible)
        .presentationBackground(Brand.navy)
        .presentationCornerRadius(24)
    }
}
