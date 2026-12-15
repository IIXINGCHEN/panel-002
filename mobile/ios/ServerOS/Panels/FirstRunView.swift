import SwiftUI
import UIKit

/// First run: where your workspace lives. ServerOS Cloud, or the address of your own panel.
/// Signing in itself happens on the panel's own page.
struct FirstRunView: View {
    @EnvironmentObject private var model: AppModel
    @State private var choice: Choice
    @State private var address: String
    @State private var problem: String?
    @FocusState private var typing: Bool

    private enum Choice {
        case cloud, own
    }

    init() {
        let preset = Preferences.defaultPanel
        let isCloud = preset.contains("cloud.serveros.com")
        _choice = State(initialValue: isCloud ? .cloud : .own)
        _address = State(initialValue: isCloud ? "" : preset)
    }

    var body: some View {
        ZStack(alignment: .bottom) {
            Brand.navy.ignoresSafeArea()

            // Down to the very bottom edge, behind the home indicator and the keyboard.
            VStack(spacing: 0) {
                Spacer(minLength: 0)
                PixelBand(fade: 5)
                    .frame(height: 170)
            }
            .ignoresSafeArea()

            ScrollView {
                VStack(alignment: .leading, spacing: 0) {
                    BrandMark()
                        .padding(.top, 12)

                    Text("Sign in")
                        .font(.system(size: 30, weight: .semibold))
                        .tracking(-0.9)
                        .padding(.top, 56)
                    Text("Choose where your workspace lives.")
                        .font(.system(size: 16))
                        .foregroundStyle(Brand.muted)
                        .padding(.top, 6)

                    option(.cloud, icon: "cloud", title: "ServerOS Cloud", detail: "cloud.serveros.com")
                        .padding(.top, 28)

                    option(.own, icon: "globe", title: "Self-hosted panel", detail: "Your own address")
                        .padding(.top, 12)

                    if choice == .own {
                        addressField
                            .padding(.top, 10)
                            .transition(.opacity.combined(with: .move(edge: .top)))
                    }

                    if let problem {
                        Text(problem)
                            .font(.system(size: 14))
                            .foregroundStyle(Brand.danger)
                            .padding(.top, 10)
                    }

                    Button("Continue", action: go)
                        .buttonStyle(RoyalButtonStyle())
                        .padding(.top, 24)

                    Text("You sign in on your panel’s own page, with your usual method: password, passkey, Google, GitHub or SSO.")
                        .font(.system(size: 13))
                        .foregroundStyle(Brand.muted)
                        .multilineTextAlignment(.center)
                        .frame(maxWidth: .infinity)
                        .padding(.top, 16)
                }
                .padding(.horizontal, 22)
                .padding(.bottom, 170)
            }
            .scrollDismissesKeyboard(.interactively)
        }
        .foregroundStyle(Brand.ink)
        .preferredColorScheme(.dark)
    }

    private var addressField: some View {
        TextField("", text: $address, prompt: Text("panel.example.com").foregroundStyle(Color(hex: 0x5D5F6B)))
            .font(.system(size: 15, design: .monospaced))
            .keyboardType(.URL)
            .textContentType(.URL)
            .textInputAutocapitalization(.never)
            .autocorrectionDisabled()
            .submitLabel(.go)
            .onSubmit(go)
            .focused($typing)
            .foregroundStyle(Brand.ink)
            .tint(Brand.periwinkle)
            .padding(.horizontal, 12)
            .frame(height: 46)
            .background(RoundedRectangle(cornerRadius: 9, style: .continuous).fill(Brand.sunk))
            .overlay(RoundedRectangle(cornerRadius: 9, style: .continuous).strokeBorder(Color(hex: 0x2A2938)))
    }

    private func option(_ value: Choice, icon: String, title: String, detail: String) -> some View {
        let on = choice == value

        return Button {
            UISelectionFeedbackGenerator().selectionChanged()
            withAnimation(.snappy(duration: 0.25)) {
                choice = value
                problem = nil
            }
            typing = value == .own
        } label: {
            HStack(alignment: .top, spacing: 12) {
                Image(systemName: icon)
                    .font(.system(size: 18))
                    .foregroundStyle(Brand.periwinkle)
                    .frame(width: 22)
                    .padding(.top, 1)
                VStack(alignment: .leading, spacing: 3) {
                    Text(title)
                        .font(.system(size: 16, weight: .medium))
                        .foregroundStyle(Brand.ink)
                    Text(detail)
                        .font(.system(size: 14))
                        .foregroundStyle(Brand.muted)
                }
                Spacer(minLength: 8)
                ZStack {
                    Circle().fill(on ? Brand.royal : Color.clear)
                    Circle().strokeBorder(on ? Brand.royal : Color(hex: 0x4A4960), lineWidth: 1.5)
                    if on {
                        Circle().fill(Color.white).frame(width: 8, height: 8)
                    }
                }
                .frame(width: 20, height: 20)
            }
            .padding(.horizontal, 16)
            .padding(.vertical, 14)
            .background(RoundedRectangle(cornerRadius: 12, style: .continuous).fill(Brand.card))
            .overlay(
                RoundedRectangle(cornerRadius: 12, style: .continuous)
                    .strokeBorder(on ? Brand.royal : Brand.edge, lineWidth: on ? 1.5 : 1)
            )
            .contentShape(Rectangle())
        }
        .buttonStyle(.plain)
        .accessibilityAddTraits(on ? .isSelected : [])
    }

    private func go() {
        let result: Result<URL, PanelAddress.Problem> = choice == .cloud
            ? .success(PanelAddress.cloud)
            : PanelAddress.parse(address)

        switch result {
        case let .success(url):
            problem = nil
            typing = false
            model.choose(panel: url)
        case let .failure(reason):
            UINotificationFeedbackGenerator().notificationOccurred(.error)
            withAnimation(.snappy(duration: 0.2)) {
                problem = reason.message
            }
        }
    }
}
