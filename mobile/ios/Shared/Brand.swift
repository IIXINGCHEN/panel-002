import SwiftUI
import UIKit

/// The brand's colours and type, the same as the dashboard and serveros.com.
enum Brand {
    static let blue = Color(hex: 0x4C5EE6)
    /// The dashboard's dark page, so opening the app doesn't change colour on the way in.
    static let ink = Color(hex: 0x090915)
    static let ice = Color(hex: 0xF7F8FE)
    static let periwinkle = Color(hex: 0xA3B0E5)
    static let danger = Color(hex: 0xFFB1A8)

    static let uiInk = UIColor(red: 0x09 / 255, green: 0x09 / 255, blue: 0x15 / 255, alpha: 1)
}

extension Color {
    init(hex: UInt32) {
        self.init(
            .sRGB,
            red: Double((hex >> 16) & 0xFF) / 255,
            green: Double((hex >> 8) & 0xFF) / 255,
            blue: Double(hex & 0xFF) / 255
        )
    }
}

/// Mona Sans for headings and Spline Sans for everything else, cut to the weights we use
/// (Resources/Fonts). They grow with the phone's text size.
extension Font {
    static func heading(_ size: CGFloat) -> Font {
        .custom("ServerOS-Heading", size: size, relativeTo: .largeTitle)
    }

    static func text(_ size: CGFloat) -> Font {
        .custom("ServerOS-Text", size: size, relativeTo: .body)
    }

    static func strong(_ size: CGFloat) -> Font {
        .custom("ServerOS-Strong", size: size, relativeTo: .body)
    }
}

extension View {
    func heading(_ size: CGFloat) -> some View {
        font(.heading(size))
            .tracking(-size * 0.035)
            .multilineTextAlignment(.center)
            .accessibilityAddTraits(.isHeader)
    }
}

/// The ServerOS symbol and name.
struct Wordmark: View {
    var height: CGFloat = 22

    var body: some View {
        Image("Wordmark")
            .resizable()
            .scaledToFit()
            .frame(height: height)
            .accessibilityLabel("ServerOS")
    }
}

/// The one thing to do on a screen: white, with ink text.
struct PrimaryButtonStyle: ButtonStyle {
    @Environment(\.isEnabled) private var isEnabled

    func makeBody(configuration: Configuration) -> some View {
        configuration.label
            .font(.strong(17))
            .foregroundStyle(Brand.ink)
            .frame(maxWidth: .infinity, minHeight: 54)
            .background(
                RoundedRectangle(cornerRadius: 14, style: .continuous)
                    .fill(LinearGradient(colors: [.white, Color(hex: 0xE7EAFB)], startPoint: .top, endPoint: .bottom))
            )
            .opacity(isEnabled ? 1 : 0.6)
            .pressed(configuration.isPressed)
    }
}

/// Everything else you can do on a screen.
struct SecondaryButtonStyle: ButtonStyle {
    func makeBody(configuration: Configuration) -> some View {
        configuration.label
            .font(.strong(17))
            .foregroundStyle(.white)
            .frame(maxWidth: .infinity, minHeight: 54)
            .background(RoundedRectangle(cornerRadius: 14, style: .continuous).fill(Color(hex: 0x1C1D33)))
            .overlay(
                RoundedRectangle(cornerRadius: 14, style: .continuous)
                    .strokeBorder(Color(hex: 0x34365A), lineWidth: 0.5)
            )
            .pressed(configuration.isPressed)
    }
}

private extension View {
    func pressed(_ down: Bool) -> some View {
        scaleEffect(down ? 0.97 : 1)
            .animation(.easeOut(duration: 0.15), value: down)
    }
}
