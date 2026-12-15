import SwiftUI

/// The pixel band from the sign-in pages (WelcomeBand.vue): square cells, each picking between
/// two neighbouring colours on a 4x4 ordered dither, purple through royal blue. The top rows
/// thin out on the same dither, so the band dissolves into the navy instead of a hard edge.
struct PixelBand: View {
    var cell: CGFloat = 12
    var fade = 4

    private static let hexes: [UInt32] = [
        0xC4A8FF, 0xA879FF, 0x8F72FB, 0x7668F6, 0x5D62EA, 0x4455D9,
        0x3A49C9, 0x4455D9, 0x5D62EA, 0x7668F6, 0x8F72FB, 0xA879FF,
    ]
    private static let colours: [Color] = hexes.map { Color(hex: $0) }

    private static let bayer = [0, 8, 2, 10, 12, 4, 14, 6, 3, 11, 1, 9, 15, 7, 13, 5]

    var body: some View {
        Canvas { context, size in
            let columns = Int((size.width / cell).rounded(.up))
            let rows = Int((size.height / cell).rounded(.up))
            let count = Self.colours.count

            for row in 0 ..< rows {
                for column in 0 ..< columns {
                    let threshold = (Double(Self.bayer[(row & 3) * 4 + (column & 3)]) + 0.5) / 16
                    if row < fade && threshold > Double(row + 1) / Double(fade + 1) {
                        continue
                    }

                    let across = 0.72 * Double(column) / Double(max(columns, 1))
                    let down = 0.28 * Double(row) / Double(max(rows, 1))
                    let t = (across + down) * 0.5 + 0.18
                    let at = (t - t.rounded(.down)) * Double(count)
                    let index = Int(at)
                    let pick = at - Double(index) > threshold ? (index + 1) % count : index

                    let square = CGRect(x: CGFloat(column) * cell, y: CGFloat(row) * cell, width: cell, height: cell)
                    context.fill(Path(square), with: .color(Self.colours[pick]))
                }
            }
        }
        .accessibilityHidden(true)
    }
}
