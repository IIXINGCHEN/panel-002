import SwiftUI
import UIKit
import WidgetKit

/// Murphy, the robot from Ask AI (AssistantRobot.vue in the panel): the same picture and the same
/// eyes, drawn on his screen. He blinks, looks about, smiles when you tap him and sleeps while the
/// app is locked.
struct Murphy: View {
    enum Mood {
        case calm, happy, searching, asleep
    }

    var mood: Mood = .calm
    /// Where he looks when he's calm.
    var look = CGPoint(x: 4, y: 2)

    @Environment(\.accessibilityReduceMotion) private var still
    @State private var blinking = false
    @State private var glance: CGPoint?
    @State private var tapped = false

    private static let reading = [
        CGPoint(x: 10, y: -2), CGPoint(x: -9, y: -1), CGPoint(x: 3, y: 6), CGPoint(x: 12, y: 2),
    ]

    private var shown: Mood {
        tapped && mood != .asleep ? .happy : mood
    }

    var body: some View {
        let at = glance ?? look

        MurphyPicture(
            eyes: Eyes(
                open: blinking ? 0.08 : 1,
                x: at.x,
                y: at.y,
                smile: shown == .happy ? 1 : 0,
                sleep: shown == .asleep ? 1 : 0
            ),
            lit: shown == .calm || shown == .happy
        )
        .phaseAnimator(still ? [0] : [-5, 5]) { robot, y in
            robot.offset(y: y)
        } animation: { _ in
            .easeInOut(duration: 2.4)
        }
        .contentShape(Rectangle())
        .onTapGesture(perform: poke)
        .task(id: shown) { await live() }
        .animation(.spring(duration: 0.35, bounce: 0.3), value: shown)
        .accessibilityHidden(true)
    }

    private func poke() {
        guard mood != .asleep, !tapped else {
            return
        }
        UIImpactFeedbackGenerator(style: .soft).impactOccurred()
        tapped = true
        Task {
            try? await Task.sleep(for: .seconds(1.4))
            tapped = false
        }
    }

    /// Blinks now and then, and looks about while he's searching.
    private func live() async {
        glance = nil
        blinking = false
        guard !still, shown == .calm || shown == .searching else {
            return
        }

        var turn = 0
        while !Task.isCancelled {
            if shown == .searching {
                withAnimation(.easeOut(duration: 0.35)) {
                    glance = Self.reading[turn % Self.reading.count]
                }
                turn += 1
            }
            try? await Task.sleep(for: .seconds(shown == .searching ? 1.1 : .random(in: 2.4 ... 4.6)))
            guard !Task.isCancelled else {
                return
            }
            if shown == .calm || turn % 3 == 0 {
                withAnimation(.easeOut(duration: 0.09)) { blinking = true }
                try? await Task.sleep(for: .milliseconds(130))
                withAnimation(.easeOut(duration: 0.09)) { blinking = false }
            }
        }
    }
}

/// Murphy standing still, as he is in a widget: iOS draws those once, and nothing in them moves.
struct MurphyPicture: View {
    var eyes: Eyes
    var lit = true

    init(_ mood: Murphy.Mood, look: CGPoint = CGPoint(x: 4, y: 2)) {
        eyes = Eyes(open: 1, x: look.x, y: look.y, smile: mood == .happy ? 1 : 0, sleep: mood == .asleep ? 1 : 0)
        lit = mood != .asleep
    }

    init(eyes: Eyes, lit: Bool) {
        self.eyes = eyes
        self.lit = lit
    }

    var body: some View {
        ZStack {
            Image("Murphy")
                .resizable()
                .keepsItsColours()
            Image("MurphyHalo")
                .resizable()
                .keepsItsColours()
                .opacity(lit ? 1 : 0)
                .animation(.easeOut(duration: 0.5), value: lit)
            eyes
        }
        .aspectRatio(Eyes.size.width / Eyes.size.height, contentMode: .fit)
        .accessibilityHidden(true)
    }
}

private extension Image {
    /// In a tinted or clear widget iOS would make him a white shape.
    @ViewBuilder
    func keepsItsColours() -> some View {
        if #available(iOS 18.0, *) {
            widgetAccentedRenderingMode(.fullColor)
        } else {
            self
        }
    }
}

/// The eyes. They're drawn flat, then turned to sit on the screen he looks out of.
struct Eyes: View, Animatable {
    /// The picture's size, and where it was cut from the 960 px original.
    static let size = CGSize(width: 696, height: 632)
    private static let cut = CGPoint(x: 128, y: 132)
    private static let tilt = CGAffineTransform(a: 1.828, b: 0.31068, c: -0.15371, d: 1.9417, tx: 397.519, ty: 597.113)

    var open: CGFloat
    var x: CGFloat
    var y: CGFloat
    var smile: CGFloat
    var sleep: CGFloat

    var animatableData: AnimatablePair<AnimatablePair<CGFloat, AnimatablePair<CGFloat, CGFloat>>, AnimatablePair<CGFloat, CGFloat>> {
        get { .init(.init(open, .init(x, y)), .init(smile, sleep)) }
        set {
            open = newValue.first.first
            x = newValue.first.second.first
            y = newValue.first.second.second
            smile = newValue.second.first
            sleep = newValue.second.second
        }
    }

    var body: some View {
        let light = Color(hex: 0xEBF8FF)

        Canvas { context, size in
            let scale = size.width / Self.size.width
            context.scaleBy(x: scale, y: scale)
            context.translateBy(x: -Self.cut.x, y: -Self.cut.y)
            context.scaleBy(x: 0.96, y: 0.96)
            context.concatenate(Self.tilt)

            for side in [-49.0, 49.0] {
                var eye = context
                eye.translateBy(x: side, y: 0)

                var awake = eye
                awake.opacity = Double(max(0, min(1, 1 - smile - sleep)))
                var lid = awake
                // Closes towards the lid, not the middle of the eye.
                lid.translateBy(x: 0, y: -8)
                lid.scaleBy(x: 1, y: open)
                lid.translateBy(x: 0, y: 8)
                let white = Self.arc(from: 0, radius: CGSize(width: 30, height: 30), centre: CGPoint(x: 0, y: -8))
                lid.fill(white, with: .color(light))
                lid.clip(to: white)
                lid.fill(Path(ellipseIn: CGRect(x: x - 13, y: y - 13, width: 26, height: 26)), with: .color(Color(hex: 0x020718)))
                awake.fill(
                    Path(roundedRect: CGRect(x: -26, y: -23, width: 52, height: 7), cornerRadius: 3),
                    with: .color(Color(hex: 0x82B6FF))
                )

                let line = StrokeStyle(lineWidth: 12, lineCap: .round)
                var smiling = eye
                smiling.opacity = Double(max(0, min(1, smile)))
                smiling.translateBy(x: 0, y: 8 * (1 - smile))
                smiling.stroke(Self.arc(from: 180, radius: CGSize(width: 24, height: 27), centre: CGPoint(x: 0, y: 11)), with: .color(light), style: line)

                var asleep = eye
                asleep.opacity = Double(max(0, min(1, sleep))) * 0.75
                asleep.stroke(Self.arc(from: 0, radius: CGSize(width: 24, height: 14), centre: CGPoint(x: 0, y: -2)), with: .color(Color(hex: 0x82B6FF)), style: line)
            }
        }
    }

    /// Half an oval: the bottom half from 0 degrees, the top half from 180.
    private static func arc(from start: Double, radius: CGSize, centre: CGPoint) -> Path {
        var path = Path()
        path.addRelativeArc(center: .zero, radius: 1, startAngle: .degrees(start), delta: .degrees(180))

        return path.applying(
            CGAffineTransform(translationX: centre.x, y: centre.y).scaledBy(x: radius.width, y: radius.height)
        )
    }
}

/// Murphy over the light from serveros.com's front page: it comes up from the middle, and he
/// settles above it.
struct MurphyStage: View {
    var mood: Murphy.Mood = .calm
    var look = CGPoint(x: 4, y: 2)
    var width: CGFloat
    /// How bright the light is: dimmer while the app is locked.
    var glow = 1.0

    @Environment(\.accessibilityReduceMotion) private var still
    @State private var arrived = false

    var body: some View {
        Murphy(mood: mood, look: look)
            .frame(width: width)
            .offset(y: arrived || still ? 0 : -28)
            .opacity(arrived ? 1 : 0)
            .background {
                // The bright line sits just under him.
                Image("HeroLight")
                    .resizable()
                    .frame(width: width * 2, height: width * 2 * 1192 / 1800)
                    // Dimmed, its white line would go grey, so it's tinted blue.
                    .colorMultiply(glow < 1 ? Color(hex: 0x8294FF) : .white)
                    .scaleEffect(x: arrived || still ? 1 : 0.55)
                    .opacity(arrived ? glow : 0)
                    .offset(y: width * 0.38)
                    .blendMode(.screen)
                    .allowsHitTesting(false)
                    .accessibilityHidden(true)
            }
            .onAppear {
                withAnimation(still ? .easeOut(duration: 0.2) : .spring(duration: 0.8, bounce: 0.25)) {
                    arrived = true
                }
            }
    }
}
