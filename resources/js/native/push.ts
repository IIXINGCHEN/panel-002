import { sendJson } from '@/components/updates/updates';
import { askForPush, inNativeApp } from '@/native/bridge';
import phoneAlerts from '@/routes/phone-alerts';

// Alerts on the phone the ServerOS app is on. The page asks the app (bridge.ts), the app asks the
// phone's owner and Apple, and answers with the phone's token in a "serveros:push" event. The page
// hands that to the panel, which sends the alerts (App\Support\Push).

type Answer =
    | {
          state: 'on';
          token: string;
          app: string;
          sandbox: boolean;
          name: string;
      }
    /** Turned down in iOS: it only asks once, so Settings is the way back. */
    | { state: 'denied' }
    /** Never asked, or this build of the app can't get alerts. */
    | { state: 'off' | 'unavailable' };

export type TurnedOn = 'on' | 'denied' | 'unavailable' | 'old-app' | 'failed';

/** Who turned alerts on here. Kept past signing out, so signing in again brings them back. */
const KEY = 'serveros.phone-alerts';

function remembered(): string | null {
    try {
        return localStorage.getItem(KEY);
    } catch {
        return null;
    }
}

function remember(user: number | null): void {
    try {
        if (user === null) {
            localStorage.removeItem(KEY);
        } else {
            localStorage.setItem(KEY, String(user));
        }
    } catch {
        // Nothing to remember it in: the next start of the app just doesn't check again.
    }
}

/** The app's answer, or null when none comes: an app from before alerts ignores the question. */
function ask(prompt: boolean): Promise<Answer | null> {
    return new Promise((resolve) => {
        const done = (answer: Answer | null): void => {
            clearTimeout(timer);
            window.removeEventListener('serveros:push', heard);
            resolve(answer);
        };
        const heard = (event: Event): void =>
            done((event as CustomEvent<Answer>).detail);
        // The first time, someone has to read and answer what iOS asks.
        const timer = setTimeout(() => done(null), prompt ? 60_000 : 15_000);
        window.addEventListener('serveros:push', heard);
        if (!askForPush(prompt)) done(null);
    });
}

async function register(answer: Answer, asked: boolean): Promise<boolean> {
    if (answer.state !== 'on') return false;
    const { token, app, sandbox, name } = answer;
    try {
        await sendJson('POST', phoneAlerts.store.url(), {
            token,
            app,
            sandbox,
            name,
            asked,
        });

        return true;
    } catch {
        return false;
    }
}

export async function turnOnPhoneAlerts(user: number): Promise<TurnedOn> {
    const answer = await ask(true);
    if (answer === null) return 'old-app';
    if (answer.state === 'denied') return 'denied';
    if (answer.state !== 'on') return 'unavailable';
    if (!(await register(answer, true))) return 'failed';
    remember(user);

    return 'on';
}

export async function turnOffPhoneAlerts(): Promise<boolean> {
    try {
        await sendJson('DELETE', phoneAlerts.destroy.url());
    } catch {
        return false;
    }
    remember(null);

    return true;
}

let checked: number | null = null;

/**
 * Once each time the app starts or someone signs in: a phone's token can change, and a new
 * sign-in has none. Only for whoever turned alerts on here, and it never asks anything.
 */
export function keepPhoneAlertsOn(user: number | null): void {
    if (user === null || !inNativeApp()) {
        checked = null;

        return;
    }
    if (checked === user || remembered() !== String(user)) return;
    checked = user;
    void ask(false).then((answer) => {
        if (answer) void register(answer, false);
    });
}
