import type { PostHog } from 'posthog-js';
import { scrubEvent, scrubRequest } from '@/lib/analyticsPrivacy';
import { CONSENT_EVENT, hasConsent } from '@/lib/consent';
import type { Consent } from '@/lib/consent';

const KEY = import.meta.env.VITE_POSTHOG_KEY as string | undefined;

// Databuddy, beside PostHog and under the same consent. It runs only when the panel is built with
// VITE_DATABUDDY_CLIENT_ID (ServerOS's hosted panel, which shares a website with serveros.com), so a
// self-hosted panel sends nothing.
const DATABUDDY = import.meta.env.VITE_DATABUDDY_CLIENT_ID as
    | string
    | undefined;

// The one-time links analyticsPrivacy.ts blanks for PostHog: Databuddy masks their tokens.
const ONE_TIME_PATHS = [
    '/reset-password/*',
    '/invitations/*',
    '/invitations/*/accept',
    '/_domain/handoff/*',
    '/email/verify/*/*',
    '/waitlist/unsubscribe/*',
    '/status/*/subscribe/*',
    '/status/*/unsubscribe/*',
];

type Databuddy = typeof import('@databuddy/sdk');
let databuddy: Promise<Databuddy | null> | null = null;

function startDatabuddy(): Promise<Databuddy | null> {
    if (!DATABUDDY) return Promise.resolve(null);
    databuddy ??= import('@databuddy/sdk').then((sdk) => {
        sdk.init({
            clientId: DATABUDDY,
            // Read before every event, so a "no" given later stops it and forgets the visitor.
            consent: () => hasConsent('analytics'),
            autocapture: { webVitals: true, errors: true, outgoingLinks: true },
            // Page text and typed input are masked in recordings.
            replay: true,
            skipPaths: ['/admin/**'],
            maskPaths: ONE_TIME_PATHS,
        });
        sdk.setGlobalProperties({ app: source });
        return sdk;
    });

    return databuddy;
}

let client: PostHog | null = null;
let loading: Promise<PostHog | null> | null = null;
const queued: [string, Record<string, unknown>][] = [];

async function start(): Promise<PostHog | null> {
    if (!KEY) return null;
    if (client) {
        client.opt_in_capturing();
        return client;
    }
    loading ??= import('posthog-js').then(({ default: posthog }) => {
        posthog.init(KEY, {
            api_host:
                (import.meta.env.VITE_POSTHOG_HOST as string | undefined) ??
                'https://eu.i.posthog.com',
            ui_host:
                (import.meta.env.VITE_POSTHOG_UI_HOST as string | undefined) ??
                'https://eu.posthog.com',
            capture_pageview: 'history_change',
            capture_pageleave: true,
            enable_heatmaps: true,
            person_profiles: 'identified_only',
            mask_all_text: source === 'panel',
            mask_all_element_attributes: source === 'panel',
            before_send: (event) => scrubEvent(event),
            session_recording: {
                maskAllInputs: true,
                maskTextSelector: source === 'panel' ? '*' : null,
                maskCapturedNetworkRequestFn: (request) =>
                    scrubRequest(request),
            },
        });
        posthog.register({ app: source });
        client = posthog;
        for (const [event, properties] of queued.splice(0)) {
            posthog.capture(event, properties);
        }
        return posthog;
    });

    return loading;
}

function stop(): void {
    if (!client) return;
    client.opt_out_capturing();
    client.reset();
}

let source: 'site' | 'panel' = 'site';

export function initAnalytics(app: 'site' | 'panel'): void {
    source = app;
    if (typeof window === 'undefined' || (!KEY && !DATABUDDY)) return;
    if (hasConsent('analytics')) {
        void start();
        void startDatabuddy();
    }
    window.addEventListener(CONSENT_EVENT, (event) => {
        if ((event as CustomEvent<Consent>).detail.analytics) {
            void start();
            void startDatabuddy();
        } else stop();
    });
}

export function track(
    event: string,
    properties: Record<string, unknown> = {},
): void {
    if (!hasConsent('analytics')) return;
    void startDatabuddy().then((sdk) => sdk?.track(event, properties));
    if (!KEY) return;
    if (client) client.capture(event, properties);
    else {
        queued.push([event, properties]);
        void start();
    }
}

export function identify(userId: number | string): void {
    if (!hasConsent('analytics')) return;
    void startDatabuddy().then((sdk) => sdk?.identify(String(userId)));
    if (!KEY) return;
    void start().then((posthog) => posthog?.identify(String(userId)));
}
