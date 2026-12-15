// The panel's side of the bridge to the ServerOS iOS and Android apps. The apps answer only the
// main frame of the panel they were pointed at: iOS through a WKScriptMessageHandler named
// "serveros", Android through a WebMessageListener object named ServerOSNative. In a normal
// browser neither exists and every call here does nothing, so pages can call these freely.
//
// Every message is JSON with a version, so an older app can ignore what it doesn't know. Nothing
// sent over the bridge may carry a secret, and nothing the bridge offers returns one.

export type HapticStyle =
    | 'selection'
    | 'light'
    | 'medium'
    | 'success'
    | 'warning'
    | 'error';

/**
 * An alert as the phone shows it (App\Support\Push\PushMessage): a locked phone shows only the
 * title; the path is the page a tap opens, on this panel.
 */
export type PhoneNotification = {
    title: string;
    body: string;
    path: string;
    thread: string;
};

export type BridgeMessage =
    | { type: 'haptic'; style: HapticStyle }
    | { type: 'notify'; after: number; notification: PhoneNotification };

type Poster = { postMessage: (message: string) => void };

declare global {
    interface Window {
        webkit?: { messageHandlers?: { serveros?: Poster } };
        ServerOSNative?: Poster;
    }
}

const VERSION = 1;

function channel(): Poster | null {
    if (typeof window === 'undefined') {
        return null;
    }

    return (
        window.webkit?.messageHandlers?.serveros ??
        window.ServerOSNative ??
        null
    );
}

/** Whether the panel is open inside the ServerOS app, rather than in a browser. */
export function inNativeApp(): boolean {
    return channel() !== null;
}

function post(message: BridgeMessage): void {
    const to = channel();
    if (!to) {
        return;
    }

    try {
        to.postMessage(JSON.stringify({ v: VERSION, ...message }));
    } catch {
        // An app that can't take the message is no reason to break the page.
    }
}

/** A light tap from the phone, in the app; nothing in a browser. */
export function haptic(style: HapticStyle): void {
    post({ type: 'haptic', style });
}

/**
 * A test alert, shown by the phone after `after` seconds, so there's time to lock it first. The
 * app asks for permission to notify the first time. Nothing in a browser.
 */
export function testNotification(
    notification: PhoneNotification,
    after = 5,
): void {
    post({ type: 'notify', after, notification });
}
