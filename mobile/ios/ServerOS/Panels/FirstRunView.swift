import SwiftUI
import UIKit

/// First run: Murphy, and where your workspace lives. ServerOS Cloud is one tap; your own panel
/// needs its address. Signing in itself happens on the panel's own page.
struct FirstRunView: View {
    @EnvironmentObject private var model: AppModel
    @Environment(\.verticalSizeClass) private var height
    /// The heading and the buttons, which grow with the phone's text size.
    @ScaledMetric(relativeTo: .body) private var columnHeight: CGFloat = 232
    @State private var step: Step
    @State private var address: String
    @State private var problem: String?
    @State private var leaving = false
    @FocusState private var typing: Bool

    private enum Step {
        case welcome, address
    }

    init() {
        let preset = Preferences.defaultPanel
        let isCloud = preset.contains("cloud.serveros.com")
        _step = State(initialValue: isCloud ? .welcome : .address)
        _address = State(initialValue: isCloud ? "" : preset)
    }

    var body: some View {
        ZStack {
            Brand.ink.ignoresSafeArea()

            VStack(spacing: 0) {
                header
                GeometryReader { space in
                    if height == .compact {
                        HStack(spacing: 40) {
                            murphy(width: min(space.size.width * 0.32, space.size.height))
                            column
                        }
                        .frame(width: space.size.width, height: space.size.height)
                    } else {
                        VStack(spacing: 0) {
                            Spacer(minLength: 0)
                            murphy(width: murphyWidth(in: space.size))
                            Spacer(minLength: 0)
                            column
                        }
                        .frame(width: space.size.width, height: space.size.height)
                    }
                }
            }
            .padding(.horizontal, 24)
            .padding(.bottom, 12)
        }
        .foregroundStyle(.white)
        .preferredColorScheme(.dark)
        .dynamicTypeSize(...DynamicTypeSize.accessibility1)
    }

    private var header: some View {
        ZStack {
            Wordmark()
            if step == .address {
                Button {
                    go(to: .welcome)
                } label: {
                    Image(systemName: "chevron.left")
                        .font(.system(size: 18, weight: .semibold))
                        .frame(width: 44, height: 44)
                        .contentShape(Rectangle())
                }
                .buttonStyle(.plain)
                .accessibilityLabel("Back")
                .frame(maxWidth: .infinity, alignment: .leading)
                .offset(x: -12)
                .transition(.opacity)
            }
        }
        .frame(height: 44)
        .padding(.top, 4)
    }

    /// As big as the room over the buttons lets him be, which is less with the keyboard up.
    private func murphyWidth(in space: CGSize) -> CGFloat {
        let room = (space.height - columnHeight - 48) / 0.91

        return max(0, min(room, space.width * (step == .welcome ? 0.92 : 0.72), 360))
    }

    private func murphy(width: CGFloat) -> some View {
        MurphyStage(
            mood: leaving ? .happy : .calm,
            // At you, or down at what you're typing.
            look: step == .welcome ? CGPoint(x: 4, y: 2) : CGPoint(x: 2, y: 9),
            width: width
        )
    }

    @ViewBuilder private var column: some View {
        switch step {
        case .welcome: welcome.transition(.blurReplace)
        case .address: ownPanel.transition(.blurReplace)
        }
    }

    private var welcome: some View {
        VStack(spacing: 12) {
            Text("Run your servers\nfrom your phone")
                .heading(42)
                .minimumScaleFactor(0.7)
                .padding(.bottom, 24)

            Button("Sign in to ServerOS") {
                open(PanelAddress.cloud)
            }
            .buttonStyle(PrimaryButtonStyle())

            Button("Use my self-hosted panel") {
                go(to: .address)
            }
            .buttonStyle(SecondaryButtonStyle())
        }
        .frame(maxWidth: 440)
    }

    private var ownPanel: some View {
        VStack(spacing: 12) {
            Text("Open your own panel")
                .heading(30)
                .minimumScaleFactor(0.7)
            Text(problem ?? "Type the address you use in your browser.")
                .font(.text(16))
                .foregroundStyle(problem == nil ? Brand.periwinkle : Brand.danger)
                .multilineTextAlignment(.center)
                .fixedSize(horizontal: false, vertical: true)
                .padding(.bottom, 8)

            addressField

            Button("Open panel", action: submit)
                .buttonStyle(PrimaryButtonStyle())
        }
        .frame(maxWidth: 440)
    }

    private var addressField: some View {
        TextField("", text: $address, prompt: Text("panel.example.com").foregroundStyle(Color(hex: 0x7F83A8)))
            .font(.text(17))
            .keyboardType(.URL)
            .textContentType(.URL)
            .textInputAutocapitalization(.never)
            .autocorrectionDisabled()
            .submitLabel(.go)
            .onSubmit(submit)
            .onChange(of: address) { _, _ in problem = nil }
            .focused($typing)
            .tint(Brand.periwinkle)
            .padding(.horizontal, 16)
            .frame(minHeight: 54)
            .background(RoundedRectangle(cornerRadius: 14, style: .continuous).fill(Color(hex: 0x04040C)))
            .overlay(
                RoundedRectangle(cornerRadius: 14, style: .continuous)
                    .strokeBorder(problem == nil ? (typing ? Brand.blue : Color(hex: 0x34365A)) : Brand.danger, lineWidth: typing || problem != nil ? 1.5 : 0.5)
            )
            .accessibilityLabel("Your panel’s address")
    }

    private func go(to next: Step) {
        UISelectionFeedbackGenerator().selectionChanged()
        typing = next == .address
        withAnimation(.smooth(duration: 0.4)) {
            step = next
            problem = nil
        }
    }

    private func submit() {
        switch PanelAddress.parse(address) {
        case let .success(url):
            open(url)
        case let .failure(reason):
            UINotificationFeedbackGenerator().notificationOccurred(.error)
            withAnimation(.snappy(duration: 0.2)) {
                problem = reason.message
            }
        }
    }

    /// Murphy smiles, then the panel's sign-in page opens.
    private func open(_ panel: URL) {
        guard !leaving else {
            return
        }
        typing = false
        leaving = true
        UIImpactFeedbackGenerator(style: .soft).impactOccurred()
        Task {
            try? await Task.sleep(for: .milliseconds(450))
            model.choose(panel: panel)
        }
    }
}
