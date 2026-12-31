import SwiftUI
import WidgetKit

/// Nothing to show, and what to do about it.
struct NoticeView: View {
    let notice: Notice
    let family: WidgetFamily

    @Environment(\.palette) private var palette

    private var text: (title: String, detail: String) {
        switch notice {
        case .signedOut: return ("Sign in", "Open ServerOS and sign in to see your servers here.")
        case .oldPanel: return ("Update your panel", "Widgets need a newer version of ServerOS on it.")
        case .unreachable: return ("Can’t reach your panel", "It’ll try again soon.")
        case .nothing: return ("Nothing here yet", "Connect a machine, or add a monitor.")
        case .gone: return ("It’s gone", "Hold the widget and press Edit to pick something else.")
        }
    }

    private var mood: Murphy.Mood {
        switch notice {
        case .signedOut: return .asleep
        case .unreachable, .gone: return .searching
        default: return .calm
        }
    }

    var body: some View {
        switch family {
        case .accessoryInline:
            Text("ServerOS: \(text.title)")
        case .accessoryCircular:
            Image(systemName: "server.rack")
                .font(.title2)
                .accessibilityLabel(text.title)
        case .accessoryRectangular:
            VStack(alignment: .leading, spacing: 2) {
                Text(text.title).font(.headline)
                Text("Open ServerOS").font(.caption).opacity(0.7)
            }
            .frame(maxWidth: .infinity, alignment: .leading)
        case .systemMedium:
            HStack(spacing: 16) {
                MurphyPicture(mood)
                    .frame(width: 96)
                words
            }
            .frame(maxHeight: .infinity)
        default:
            VStack(alignment: .leading, spacing: 0) {
                MurphyPicture(mood)
                    .frame(width: family == .systemSmall ? 62 : 110)
                Spacer(minLength: 6)
                words
            }
            .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .leading)
        }
    }

    private var words: some View {
        VStack(alignment: .leading, spacing: 2) {
            Text(text.title)
                .font(.widgetStrong(15))
            Text(text.detail)
                .font(.widget(12))
                .foregroundStyle(palette.muted)
                .minimumScaleFactor(0.85)
        }
        .frame(maxWidth: .infinity, alignment: .leading)
    }
}
