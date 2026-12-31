import { trans } from 'laravel-vue-i18n';
import { onScopeDispose, ref, shallowRef } from 'vue';
import type {
    Condition,
    Figure,
    Query,
    Unit,
    When,
} from '@/components/explore/explore';
import {
    clock,
    day,
    midway,
    QueryError,
    save,
    show,
} from '@/components/explore/explore';
import { workspacePath } from '@/lib/workspaceRoute';

export type Cause = {
    field: string;
    label: string;
    name: string | null;
    /** How it's said: "status 504", "no name". */
    said: string;
    value: number | null;
    usual: number | null;
    /** What the figure is with this one left out. */
    without: number | null;
    /** How much of the change is this one, in percent, when they add up. */
    share: number | null;
};

export type Happened = {
    at: number;
    text: string;
    app: string | null;
    machine: string | null;
    /** About the same app or machine as the chart. */
    same: boolean;
    deploy: boolean;
};

export type Related = {
    kind: string;
    title: string;
    name: string | null;
    text: string;
    unit: Unit;
    now: number | null;
    usual: number | null;
    up: boolean;
    moved: boolean;
};

/** Why a chart looks the way it does, all of it worked out from the readings. */
export type Reasons = {
    verdict: 'moved' | 'climbing' | 'steady' | 'empty';
    figure: Figure;
    /** Which of their own metrics it is. */
    name: string | null;
    text: string;
    query: Query;
    from: number;
    to: number;
    focus: { field: string; label: string; name: string | null }[];
    stretch: {
        from: number;
        to: number;
        going: boolean;
        earlier: boolean;
    } | null;
    value: number | null;
    usual: number | null;
    up: boolean | null;
    change: number | null;
    against: 'day' | 'week' | 'before' | 'after' | null;
    climb: {
        from: number;
        to: number;
        perDay: number;
        fullAt: number | null;
    } | null;
    causes: Cause[];
    even: string[];
    events: Happened[];
    related: Related[];
    messages: { app: string; text: string; count: number; new: boolean }[];
    traces: {
        id: string;
        app: string;
        name: string;
        at: number;
        ms: number;
        error: boolean;
        failure: string | null;
    }[];
    /** The question with what's behind it filled in. */
    narrowed: string;
    took: number;
};

export type WhyAsked = ({ query: Query } | { text: string }) &
    When & {
        filters?: Condition[];
        /** The part to explain, when it's known which. */
        stretch?: { from: number; to: number };
    };

export function useWhy() {
    const why = shallowRef<Reasons | null>(null);
    const error = ref<string | null>(null);
    const looking = ref(false);
    let current = 0;

    async function explain(asked: WhyAsked): Promise<void> {
        const mine = ++current;
        looking.value = true;
        error.value = null;
        try {
            const said = await save<{ why: Reasons }>(
                'POST',
                workspacePath('/monitors/explore/why'),
                asked,
            );
            if (mine === current) why.value = said.why;
        } catch (e) {
            if (mine !== current) return;
            why.value = null;
            error.value =
                (e instanceof QueryError || e instanceof Error) && e.message
                    ? e.message
                    : trans('That couldn’t be worked out. Try again.');
        }
        if (mine === current) looking.value = false;
    }

    function clear(): void {
        current++;
        why.value = null;
        error.value = null;
        looking.value = false;
    }
    onScopeDispose(() => current++);

    return { why, error, looking, explain, clear };
}

/** A time, with the day when it isn't today. */
export function moment(at: number): string {
    const today = new Date().toDateString();

    return new Date(at * 1000).toDateString() === today
        ? clock(at)
        : `${day(at)}, ${clock(at)}`;
}

/** What's being talked about: "Duration p95 (GET /cart)". */
export function subject(why: Reasons): string {
    const of = why.name ?? (why.figure.of ? trans(why.figure.of) : null);
    const label = trans(why.figure.label);
    const focus = why.focus
        .map((one) => one.name ?? trans('no name'))
        .join(', ');

    return `${of === null ? label : `${of} ${label}`}${focus === '' ? '' : ` (${focus})`}`;
}

function against(why: Reasons): string {
    return why.against === null
        ? ''
        : {
              day: trans('at the same time the day before'),
              week: trans('at the same time the week before'),
              before: trans('before that'),
              after: trans('after that'),
          }[why.against];
}

/** The finding on one line, and how that compares under it. */
export function verdict(why: Reasons): { title: string; detail: string } {
    const what = subject(why);
    const say = (value: number | null): string => show(value, why.figure.unit);
    if (why.verdict === 'empty') {
        return {
            title: trans('There are no readings in this time.'),
            detail: trans(
                'Pick a longer time, or check what it’s filtered by.',
            ),
        };
    }
    if (why.verdict === 'climbing' && why.climb) {
        const up = why.climb.perDay > 0;
        const values = { from: say(why.climb.from), to: say(why.climb.to) };
        const days =
            why.climb.fullAt === null
                ? null
                : Math.max(1, Math.round((why.climb.fullAt - why.to) / 86400));

        return {
            title: up
                ? trans(':what has climbed the whole time', { what })
                : trans(':what has come down the whole time', { what }),
            detail: `${trans('From :from to :to.', values)}${
                days === null
                    ? ''
                    : ` ${
                          days === 1
                              ? trans('At this rate it’s full in about a day.')
                              : trans(
                                    'At this rate it’s full in about :days days.',
                                    { days: String(days) },
                                )
                      }`
            }`,
        };
    }
    if (why.verdict === 'steady') {
        return {
            title: trans('Nothing out of the ordinary'),
            detail:
                why.against === null || why.usual === null || why.stretch
                    ? trans(':what is :value, and nothing in it stands out.', {
                          what,
                          value: say(why.value),
                      })
                    : trans(':what is :value. It was :usual :period.', {
                          what,
                          value: say(why.value),
                          usual: say(why.usual),
                          period: against(why),
                      }),
        };
    }
    const time = why.stretch
        ? why.stretch.earlier
            ? trans('It was already like this when the chart starts.')
            : why.stretch.going
              ? trans('Since :time, and still going.', {
                    time: moment(why.stretch.from),
                })
              : trans('From :from to :to.', {
                    from: moment(why.stretch.from),
                    to:
                        new Date(why.stretch.from * 1000).toDateString() ===
                        new Date(why.stretch.to * 1000).toDateString()
                            ? clock(why.stretch.to)
                            : moment(why.stretch.to),
                })
        : '';

    return {
        title: why.up
            ? trans(':what went up to :value', { what, value: say(why.value) })
            : trans(':what went down to :value', {
                  what,
                  value: say(why.value),
              }),
        detail: `${trans('It was :usual :period.', {
            usual: say(why.usual),
            period: against(why),
        })} ${time}`.trim(),
    };
}

/** Which one is behind it, when one is. */
export function behind(why: Reasons): string | null {
    if (why.causes.length === 0) {
        return why.even.length === 0
            ? null
            : trans('It’s much the same across every :fields.', {
                  fields: why.even
                      .map((one) => midway(trans(one)))
                      .join(trans(' and ')),
              });
    }
    // The app a request is part of has no figures of its own here.
    const first =
        why.causes.find((one) => one.share !== null || one.without !== null) ??
        why.causes[0];
    if (first.share !== null) {
        return first.share >= 95
            ? trans('All of the change is here.')
            : trans(':share of the change is here.', {
                  share: `${Math.round(first.share)}%`,
              });
    }

    return first.without === null
        ? null
        : trans('Without :name it would be :value.', {
              name: first.said,
              value: show(first.without, why.figure.unit),
          });
}

/** How long before it started, or that it was around then. */
export function before(why: Reasons, at: number): string {
    const start = why.stretch?.from ?? why.from;
    const minutes = Math.round((start - at) / 60);
    if (minutes < 2) return trans('as it started');

    return minutes < 90
        ? trans(':count minutes before', { count: String(minutes) })
        : trans(':count hours before', {
              count: String(Math.round(minutes / 60)),
          });
}

/** What happened just before that could have to do with it, for a mark on the chart. */
export function marks(why: Reasons): { at: number; label: string }[] {
    if (why.verdict !== 'moved') return [];
    const one = why.events.find((each) => each.same && each.deploy);

    return one ? [{ at: one.at, label: trans('Deploy') }] : [];
}
