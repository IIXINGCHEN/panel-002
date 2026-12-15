import SwiftUI
import UIKit

/// The sign-in pages' colours (.au in the panel's app.css): navy, royal blue and their inks.
enum Brand {
    static let navy = Color(hex: 0x14131E)
    static let sunk = Color(hex: 0x0F0E18)
    static let card = Color(hex: 0x171622)
    static let royal = Color(hex: 0x4455D9)
    static let royalPressed = Color(hex: 0x3646C9)
    static let periwinkle = Color(hex: 0x8C98FF)
    static let ink = Color(hex: 0xEDEEF0)
    static let soft = Color(hex: 0xB4B6C0)
    static let muted = Color(hex: 0x8B8E98)
    static let edge = Color(hex: 0x2C2B3D)
    static let danger = Color(hex: 0xFF9592)

    static let uiNavy = UIColor(red: 0x14 / 255, green: 0x13 / 255, blue: 0x1E / 255, alpha: 1)
}

extension Color {
    init(hex: UInt32) {
        self.init(
            .sRGB,
            red: Double((hex >> 16) & 0xFF) / 255,
            green: Double((hex >> 8) & 0xFF) / 255,
            blue: Double(hex & 0xFF) / 255,
            opacity: 1
        )
    }
}

/// The aperture mark and the name, as the sign-in pages' header has them.
struct BrandMark: View {
    var body: some View {
        HStack(spacing: 9) {
            Image("Logo")
                .renderingMode(.template)
                .resizable()
                .scaledToFit()
                .frame(width: 20, height: 22)
            Text("ServerOS")
                .font(.system(size: 19, weight: .semibold))
                .tracking(-0.57)
        }
        .foregroundStyle(Brand.ink)
        .accessibilityElement(children: .ignore)
        .accessibilityLabel("ServerOS")
    }
}

/// The royal button the sign-in pages use, with a little press.
struct RoyalButtonStyle: ButtonStyle {
    func makeBody(configuration: Configuration) -> some View {
        configuration.label
            .font(.system(size: 17, weight: .semibold))
            .foregroundStyle(.white)
            .frame(maxWidth: .infinity, minHeight: 52)
            .background(
                RoundedRectangle(cornerRadius: 12, style: .continuous)
                    .fill(configuration.isPressed ? Brand.royalPressed : Brand.royal)
            )
            .scaleEffect(configuration.isPressed ? 0.98 : 1)
            .animation(.easeOut(duration: 0.12), value: configuration.isPressed)
    }
}
