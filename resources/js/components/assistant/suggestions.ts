import { trans } from 'laravel-vue-i18n';
import type { ReiconName } from '@/components/icons/reicons';

export type Suggestion = { icon: ReiconName; text: string };

const everywhere = (): Suggestion[] => [
    {
        icon: 'rocket',
        text: trans('Deploy a web app with Postgres and Redis'),
    },
    {
        icon: 'hierarchy',
        text: trans('Set up deploys on every push to GitHub'),
    },
    {
        icon: 'search-outline',
        text: trans('Something on my server looks broken, can you look?'),
    },
    { icon: 'global', text: trans('How do I point my domain at an app?') },
];

/** What Murphy is good for on the pages under Monitors, by what's open. */
const monitoring: [RegExp, () => string[]][] = [
    [
        /\/monitors\/explore\/?$/,
        () => [
            trans('What does this chart tell me?'),
            trans('Which requests got slower today, and why?'),
            trans('Which machine is under the most pressure?'),
            trans('Make me a dashboard of what matters most here'),
        ],
    ],
    [
        /\/monitors\/dashboards\/\d+\/?$/,
        () => [
            trans('What stands out on this dashboard?'),
            trans('What should I keep an eye on here?'),
            trans('What’s missing from it? Add it'),
            trans('Set an alert on the chart that matters most'),
        ],
    ],
    [
        /\/monitors\/dashboards\/?$/,
        () => [
            trans('Make me a dashboard of how my apps are doing'),
            trans('Make me one for disk and memory on every machine'),
            trans('Which of these should I look at first?'),
        ],
    ],
    [
        /\/monitors\/alerts\/\d+\/?$/,
        () => [
            trans('Why did this go off?'),
            trans('Is the limit right?'),
            trans('What do I do about it?'),
        ],
    ],
    [
        /\/monitors\/alerts\/?$/,
        () => [
            trans('What should I have alerts on?'),
            trans('Tell me when a disk is about to fill up'),
            trans('Tell me when requests start to fail'),
        ],
    ],
    [
        /\/monitors\/traces\/[0-9a-f]{32}\/?$/i,
        () => [
            trans('Explain this trace'),
            trans('What was slow in it, and how do I fix that?'),
            trans('Does this happen often?'),
        ],
    ],
    [
        /\/monitors\/(traces|telemetry)\/?$/,
        () => [
            trans('Which requests fail most, and why?'),
            trans('What is slowing my apps down?'),
            trans('Which database queries take the most time?'),
            trans('How do I count my own things here, like orders?'),
        ],
    ],
];

export function suggestionsFor(path: string): Suggestion[] {
    const found = monitoring.find(([page]) => page.test(path))?.[1]();
    const icons: ReiconName[] = [
        'search-outline',
        'hierarchy',
        'rocket',
        'global',
    ];

    return found?.map((text, i) => ({ icon: icons[i], text })) ?? everywhere();
}
