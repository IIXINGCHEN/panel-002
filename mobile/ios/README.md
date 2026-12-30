# ServerOS for iPhone

A native shell around your ServerOS panel. Every screen is the panel itself, in its phone
layout (`SERVEROS_MOBILE`); the app adds what has to be native: the Face ID lock, the cover in
the app switcher, haptics, downloads to the share sheet and the offline screen. The panel's
messages to the app go through `resources/js/native/bridge.ts`, and the app only answers the
main frame of the panel it was pointed at.

This is a preview. Phone sign-in with device keys and confirming destructive actions with
Face ID come in the next phases.

## What you need

- A Mac with Xcode 26 and [XcodeGen](https://github.com/yonaskolb/XcodeGen) (`brew install xcodegen`).
- An Apple ID signed in under Xcode > Settings > Accounts. A free one works for your own phone:
  the build lasts 7 days, then you install it again. Push notifications need the paid
  Apple Developer Program.
- An iPhone on iOS 17 or later, with Developer Mode on (Settings > Privacy & Security).

## Run it on your phone

```sh
cd mobile/ios
cp Config/Local.example.xcconfig Config/Local.xcconfig   # then set your team id and dev panel
xcodegen
open ServerOS.xcodeproj                                    # pick your iPhone, press Run
```

Or without opening Xcode, with the phone plugged in:

```sh
xcodebuild -project ServerOS.xcodeproj -scheme ServerOS -configuration Debug \
  -destination 'platform=iOS,id=<your iPhone UDID>' -allowProvisioningUpdates \
  -derivedDataPath build build
xcrun devicectl device install app --device <device id> build/Build/Products/Debug-iphoneos/ServerOS.app
```

The first time, iOS asks you to trust the developer: Settings > General > VPN & Device
Management, then your Apple ID.

## A panel to try it against

Serve the panel on your Mac's network address with the phone layout on, and point
`SERVEROS_DEFAULT_PANEL` at it:

```sh
# .env: APP_URL=http://<mac ip>:8077, APP_DOMAIN=<mac ip>, SERVEROS_MOBILE=true
php artisan serve --host=0.0.0.0 --port=8077
```

Plain http only works for addresses on your own network; anything else must be https.

## Alerts

The panel sends them through Apple's push service (`App\Support\Push`), to phones that turned
them on in Settings › Profile. That needs the paid Apple Developer Program, once:

1. In the developer account, turn on Push Notifications for the app's bundle id, and make an APNs
   key under Keys. It downloads once, as a `.p8` file.
2. On the panel, set `APNS_PRIVATE_KEY` (the file's contents, as they are or base64-encoded),
   `APNS_KEY_ID` and `APNS_TEAM_ID`, then `php artisan config:cache`. Until all three are set the
   panel offers nobody alerts, and shows the samples below instead.
3. In `Config/Local.xcconfig`, set `SERVEROS_TEAM` to the paid team and `SERVEROS_ENTITLEMENTS` to
   `Config/Push.entitlements`, then run `xcodegen` and build.

A key only sends to apps from its own account, so a panel someone hosts themselves can't send
alerts to the store's app yet. That needs a relay.

## Trying alerts without an account

There are two ways to see how they look:

- **On your phone:** in the app, open Settings › Profile (with `SERVEROS_MOBILE` on) and send
  yourself a sample alert under Phone notifications. It arrives after 5 seconds, so lock the phone
  first: the lock screen shows only the kind of alert, the details show once you unlock, and a tap
  opens the page it's about.
- **In the Simulator, with a real push payload:** run the app in an iPhone simulator, allow
  notifications once, then:

  ```sh
  xcrun simctl push booted push/machine-offline.apns
  ```

  `push/*.apns` are in Apple's push format. `path` is the page a tap opens; it has to be a path
  on the panel the app is signed in to, or the app ignores it.
