#!/bin/sh
# Builds the App Store version of the app and uploads it to App Store Connect, where TestFlight
# picks it up. README.md > TestFlight has what to set up first.
#
#   ./testflight.sh <team id>            build and upload
#   ./testflight.sh <team id> --check    build only, and leave the .ipa in build/testflight
#
# Your Apple ID signs it, from Xcode > Settings > Accounts. To use an App Store Connect API key
# instead, set ASC_KEY_PATH (the .p8 file), ASC_KEY_ID and ASC_ISSUER_ID.
set -eu

cd "$(dirname "$0")"

team="${1:-}"
case "$team" in
    [A-Z0-9][A-Z0-9][A-Z0-9][A-Z0-9][A-Z0-9][A-Z0-9][A-Z0-9][A-Z0-9][A-Z0-9][A-Z0-9]) ;;
    *)
        echo "Usage: ./testflight.sh <team id> [--check]" >&2
        echo "The team id is 10 letters and numbers: developer.apple.com/account > Membership details." >&2
        exit 64
        ;;
esac
destination=upload
[ "${2:-}" = "--check" ] && destination=export

command -v xcodegen >/dev/null || { echo "Install XcodeGen first: brew install xcodegen" >&2; exit 1; }

out=build/testflight
rm -rf "$out"
mkdir -p "$out"

set --
if [ -n "${ASC_KEY_PATH:-}" ]; then
    set -- -authenticationKeyPath "$ASC_KEY_PATH" -authenticationKeyID "$ASC_KEY_ID" -authenticationKeyIssuerID "$ASC_ISSUER_ID"
fi

xcodegen --quiet

echo "Building…"
# These win over Config/Local.xcconfig, so a preview's own id or dev panel never goes to the store.
xcodebuild archive -quiet -project ServerOS.xcodeproj -scheme ServerOS -configuration Release \
    -destination 'generic/platform=iOS' -archivePath "$out/ServerOS.xcarchive" -allowProvisioningUpdates "$@" \
    SERVEROS_TEAM="$team" \
    SERVEROS_BUNDLE_ID=com.serveros.app \
    SERVEROS_ENTITLEMENTS=Config/Push.entitlements \
    SERVEROS_DEFAULT_PANEL=https://cloud.serveros.com

cat > "$out/export.plist" <<PLIST
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
    <key>method</key><string>app-store-connect</string>
    <key>destination</key><string>$destination</string>
    <key>teamID</key><string>$team</string>
    <key>signingStyle</key><string>automatic</string>
    <key>manageAppVersionAndBuildNumber</key><true/>
    <key>uploadSymbols</key><true/>
</dict>
</plist>
PLIST

[ "$destination" = upload ] && echo "Signing and uploading…" || echo "Signing…"
xcodebuild -exportArchive -quiet -archivePath "$out/ServerOS.xcarchive" \
    -exportOptionsPlist "$out/export.plist" -exportPath "$out" -allowProvisioningUpdates "$@"

if [ "$destination" = upload ]; then
    echo "Uploaded. It shows under TestFlight in App Store Connect once Apple has processed it, usually within the hour."
else
    echo "Signed: $out/ServerOS.ipa"
fi
