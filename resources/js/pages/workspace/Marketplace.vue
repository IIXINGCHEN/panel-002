<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import type { FilterPill } from '@/components/dash/FilterPills.vue';
import EmptyNote from '@/components/dash/EmptyNote.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import TemplateLogo from '@/components/deploy/TemplateLogo.vue';
import ReIcon from '@/components/icons/ReIcon.vue';
import type { ReiconName } from '@/components/icons/reicons';
import FieldSelect from '@/components/machines/settings/FieldSelect.vue';
import type { FieldOption } from '@/components/machines/settings/FieldSelect.vue';
import AppGrid from '@/components/marketplace/AppGrid.vue';
import AppTile from '@/components/marketplace/AppTile.vue';
import MarketFrame from '@/components/marketplace/MarketFrame.vue';
import type { MarketPlace } from '@/components/marketplace/MarketFrame.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { STEPS } from '@/components/workflows/kinds';
import type { StepKind } from '@/components/workflows/kinds';
import DeployServiceDialog from '@/components/workspace/DeployServiceDialog.vue';
import type { ServiceTemplate } from '@/components/workspace/DeployServiceDialog.vue';
import IconTip from '@/components/workspace/IconTip.vue';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import { toast } from '@/lib/toast';
import { onWorkspace } from '@/lib/workspaceRoute';
import machinesRoutes from '@/routes/workspace/machines';
import marketplaceRoutes from '@/routes/workspace/marketplace';
import workflowsRoutes from '@/routes/workspace/workflows';
import type { Workspace } from '@/types';

type App = {
    slug: string;
    name: string;
    icon: string;
    category: string;
    description: string;
    fromRepo: boolean;
    cloudflareUrl: string | null;
};
type Step = { kind: string; title: string };
type Automation = {
    key: string;
    audience: string;
    for: string;
    name: string;
    description: string;
    steps: Step[];
};
type Shared = {
    id: number;
    kind: 'app' | 'automation';
    name: string;
    description: string;
    category: string | null;
    source: string | null;
    steps: Step[];
    state: 'in_review' | 'published' | 'declined' | null;
    note: string | null;
    by: string | null;
    at: string;
};
type MachineState = 'online' | 'offline' | 'restart' | 'waiting';
type Machine = {
    id: number;
    name: string;
    provider: string | null;
    state: MachineState;
};
type Tab = 'apps' | 'automations' | 'shared' | 'yours';

const props = defineProps<{
    workspace: Workspace;
    apps: App[];
    featured: string[];
    categories: string[];
    automations: Automation[];
    audiences: Record<string, string>;
    canDeploy: boolean;
    canAutomate: boolean;
    machines: Machine[];
    workflows: { id: number; name: string }[];
    shared: Shared[];
    submissions: Shared[];
}>();

const { isNew } = useDashboardDesign();

const tab = ref<Tab>('apps');
const search = ref('');
const category = ref<string>('all');
const audience = ref<string>('all');
const shown = ref(60);

watch([tab, search, category, audience], () => (shown.value = 60));

const tabs = computed<FilterPill<Tab>[]>(() => [
    { value: 'apps', label: trans('Apps'), count: props.apps.length },
    {
        value: 'automations',
        label: trans('Automations'),
        count: props.automations.length,
    },
    { value: 'shared', label: trans('Shared'), count: props.shared.length },
    ...(props.submissions.length
        ? [
              {
                  value: 'yours' as const,
                  label: trans('Yours'),
                  count: props.submissions.length,
              },
          ]
        : []),
]);

const categoryPills = computed<FilterPill<string>[]>(() => [
    { value: 'all', label: trans('All') },
    ...props.categories.map((c) => ({
        value: c,
        label: trans(c),
        count: props.apps.filter((a) => a.category === c).length,
    })),
]);
const audiencePills = computed<FilterPill<string>[]>(() => [
    { value: 'all', label: trans('All') },
    ...Object.entries(props.audiences).map(([value, label]) => ({
        value,
        label: trans(label),
    })),
]);

const needle = computed(() => search.value.trim().toLowerCase());
const matches = (...fields: (string | null | undefined)[]): boolean =>
    needle.value === '' ||
    fields.some((f) => (f ?? '').toLowerCase().includes(needle.value));

const browsing = computed(
    () => needle.value === '' && category.value === 'all',
);
const featuredApps = computed(() =>
    props.featured
        .map((slug) => props.apps.find((a) => a.slug === slug))
        .filter((a): a is App => a !== undefined)
        .slice(0, 8),
);
const shelves = computed(() =>
    props.categories
        .map((c) => ({
            category: c,
            apps: props.apps.filter((a) => a.category === c),
        }))
        .filter((s) => s.apps.length > 0),
);
const filteredApps = computed(() =>
    props.apps.filter(
        (a) =>
            (category.value === 'all' || a.category === category.value) &&
            matches(a.name, a.description, a.category),
    ),
);
const filteredAutomations = computed(() =>
    props.automations.filter(
        (a) =>
            (audience.value === 'all' || a.audience === audience.value) &&
            matches(a.name, a.description, ...a.steps.map((s) => s.title)),
    ),
);
const filteredShared = computed(() =>
    props.shared.filter((s) => matches(s.name, s.description)),
);

// The new dashboard: one window, with the categories and the other lists down its side.
const CATEGORY_ICONS: Record<string, ReiconName> = {
    'Self-hosted': 'layers',
    Databases: 'database',
    Infrastructure: 'server',
    Apps: 'code',
    'Game servers': 'gamepad',
};
const places = computed<MarketPlace[]>(() => [
    {
        key: 'all',
        label: trans('All apps'),
        icon: 'grid',
        count: props.apps.length,
    },
    ...shelves.value.map((shelf) => ({
        key: `category:${shelf.category}`,
        label: trans(shelf.category),
        icon: CATEGORY_ICONS[shelf.category] ?? ('box' as const),
        count: shelf.apps.length,
    })),
    {
        key: 'automations',
        label: trans('Automations'),
        icon: 'hierarchy',
        count: props.automations.length,
        apart: true,
    },
    {
        key: 'shared',
        label: trans('Shared'),
        icon: 'people',
        count: props.shared.length,
    },
    ...(props.submissions.length
        ? [
              {
                  key: 'yours',
                  label: trans('Yours'),
                  icon: 'user' as const,
                  count: props.submissions.length,
              },
          ]
        : []),
]);
const place = computed(() =>
    tab.value !== 'apps'
        ? tab.value
        : category.value === 'all'
          ? 'all'
          : `category:${category.value}`,
);
function goTo(key: string): void {
    if (key === 'automations' || key === 'shared' || key === 'yours') {
        tab.value = key;

        return;
    }
    tab.value = 'apps';
    category.value = key === 'all' ? 'all' : key.slice('category:'.length);
}

// The best known of each category, for the front of the window; the rest fill in behind them.
const KNOWN =
    'home-assistant jellyfin supabase immich appwrite firefox excalidraw chatwoot mariadb clickhouse influxdb neo4j couchbase qdrant dgraph surrealdb gitlab rabbitmq prometheus vault docker-registry meilisearch kafka portainer laravel django astro nuxt angular python bun spring-boot counter-strike-2 pelican pterodactyl teamspeak mumble team-fortress-2 luanti arma-reforger'.split(
        ' ',
    );
const front = computed(() => {
    const apps = props.featured
        .map((slug) => props.apps.find((a) => a.slug === slug))
        .filter((a): a is App => a !== undefined);

    return apps.slice(0, apps.length >= 16 ? 16 : 8);
});
const frontShelves = computed(() =>
    shelves.value.map((shelf) => {
        const rest = shelf.apps.filter((a) => !front.value.includes(a));
        const known = rest.filter((a) => KNOWN.includes(a.slug));

        return {
            ...shelf,
            front: [
                ...known,
                ...rest.filter((a) => !KNOWN.includes(a.slug)),
            ].slice(0, 8),
        };
    }),
);
// Names that start with the search first, then names with it in them, then descriptions.
const rankedApps = computed(() => {
    const rank = (app: App): number => {
        const name = app.name.toLowerCase();

        return name.startsWith(needle.value)
            ? 0
            : name.includes(needle.value)
              ? 1
              : 2;
    };

    return needle.value === ''
        ? filteredApps.value
        : [...filteredApps.value].sort((a, b) => rank(a) - rank(b));
});

// Bold logos only, so they read at a glance.
const RINGS = [
    'django appwrite drupal nuxt remix qdrant jellyfin astro angular couchbase strapi element symfony nestjs',
    'grafana docker-image bun redis supabase home-assistant clickhouse discord-php gitlab meilisearch uptime-kuma vaultwarden rabbitmq chatwoot mongodb sveltekit counter-strike-2 adonisjs vault dgraph',
].map((slugs) => slugs.split(' '));
const rings = computed(() => {
    const bySlug = new Map(props.apps.map((app) => [app.slug, app]));

    return RINGS.map((slugs) =>
        slugs
            .map((slug) => bySlug.get(slug))
            .filter((app) => app !== undefined),
    );
});

const placeholder = computed(() =>
    tab.value === 'automations'
        ? trans('Search automations')
        : tab.value === 'apps'
          ? trans('Search :count apps', { count: String(props.apps.length) })
          : trans('Search'),
);

// The steps an automation runs, by name: the trigger, then up to three more.
function chips(steps: Step[]): { chips: Step[]; more: number } {
    const shown = steps.slice(0, 4);

    return { chips: shown, more: Math.max(0, steps.length - shown.length) };
}
function accent(kind: string): string {
    return STEPS[kind as StepKind]?.accent ?? '#8a8a99';
}

// Deploying an app: pick the machine (straight through when there's only one), then the usual
// deploy dialog opens on that app.
const usable = (m: Machine): boolean =>
    m.state === 'online' || m.state === 'restart';
const STATE_LABEL: Record<MachineState, string> = {
    online: trans('Online'),
    restart: trans('Restart needed'),
    offline: trans('Offline'),
    waiting: trans('Not connected yet'),
};
const picking = ref(false);
const pickFor = ref<App | null>(null);
const chosen = ref<number | null>(null);
const loading = ref(false);
const deploying = ref<{
    machineId: number;
    templates: ServiceTemplate[];
    slug: string;
} | null>(null);
const deployOpen = ref(false);

const deployBlocked = computed<string | null>(() => {
    if (!props.canDeploy) return trans('Your role can’t deploy here');
    if (props.machines.length === 0) return trans('Connect a machine first');
    if (!props.machines.some(usable))
        return trans('Deploying needs a machine that is online');

    return null;
});

function deploy(app: App): void {
    if (deployBlocked.value) return;
    pickFor.value = app;
    const ready = props.machines.filter(usable);
    chosen.value = ready[0]?.id ?? null;
    if (props.machines.length === 1 && ready.length === 1) {
        void proceed();

        return;
    }
    picking.value = true;
}

/** The new dashboard shows what the app is first, and where it can go, in the same dialog. */
function openApp(slug: string): void {
    const app = props.apps.find((a) => a.slug === slug);
    if (!app) return;
    pickFor.value = app;
    chosen.value = props.machines.find(usable)?.id ?? null;
    picking.value = true;
}

async function proceed(): Promise<void> {
    const app = pickFor.value;
    if (!app || chosen.value === null) return;
    loading.value = true;
    try {
        const response = await fetch(
            onWorkspace(
                machinesRoutes.deploy.templates({
                    workspace: props.workspace.slug,
                    machine: chosen.value,
                }),
            ).url,
            {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            },
        );
        if (!response.ok) throw new Error(String(response.status));
        deploying.value = {
            machineId: chosen.value,
            templates: (await response.json()).templates ?? [],
            slug: app.slug,
        };
        picking.value = false;
        deployOpen.value = true;
    } catch {
        toast.error(trans('Couldn’t load the templates. Try again.'));
    } finally {
        loading.value = false;
    }
}

watch(deployOpen, (open) => {
    if (!open) setTimeout(() => (deploying.value = null), 300);
});

// An automation becomes a workflow here, switched off, so you can look it over first.
const adding = ref<string | null>(null);
function addAutomation(automation: Automation): void {
    if (!props.canAutomate) return;
    adding.value = automation.key;
    router.post(
        onWorkspace(workflowsRoutes.store(props.workspace.slug)).url,
        { template: automation.key },
        {
            onError: (errors) =>
                toast.error(
                    errors.template ?? trans('Couldn’t add the automation.'),
                ),
            onFinish: () => (adding.value = null),
        },
    );
}

// Sharing your own.
const shareOpen = ref(false);
const form = useForm({
    kind: 'app' as 'app' | 'automation',
    name: '',
    description: '',
    category: props.categories[0] ?? 'Apps',
    source: '',
    workflow: (props.workflows[0]?.id ?? null) as number | null,
});
const categoryOptions = computed<FieldOption<string>[]>(() =>
    props.categories.map((c) => ({ value: c, label: trans(c) })),
);
const workflowOptions = computed<FieldOption<number | null>[]>(() =>
    props.workflows.map((w) => ({ value: w.id, label: w.name })),
);
const kinds = computed<FilterPill<'app' | 'automation'>[]>(() => [
    { value: 'app', label: trans('An app') },
    { value: 'automation', label: trans('An automation') },
]);
function share(): void {
    form.post(onWorkspace(marketplaceRoutes.submit(props.workspace.slug)).url, {
        preserveScroll: true,
        onSuccess: () => {
            shareOpen.value = false;
            form.reset();
            tab.value = 'yours';
        },
    });
}

const STATE: Record<string, { label: string; tone: string }> = {
    in_review: { label: trans('In review'), tone: 'text-status-pending' },
    published: { label: trans('Listed'), tone: 'text-status-live' },
    declined: { label: trans('Not listed'), tone: 'text-fg-muted' },
};

function day(at: string): string {
    return new Date(at).toLocaleDateString(undefined, {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    });
}

const rowList =
    'dash-box flex flex-col overflow-hidden rounded-[12px] border-[0.5px] border-edge-card bg-surface-card';
const rowItem =
    'flex items-center gap-3.5 px-4 py-3 not-last:border-b-[0.5px] not-last:border-edge-row';
const heading = 'text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary';
</script>

<template>
    <Head :title="$t('Marketplace')" />

    <DashHeader :crumbs="[{ label: $t('Marketplace') }]">
        <template v-if="canDeploy" #actions>
            <DashButton
                icon="plus"
                :label="$t('Share yours')"
                @click="shareOpen = true"
            />
        </template>
    </DashHeader>

    <component
        :is="isNew ? MarketFrame : 'div'"
        v-bind="
            isNew
                ? {
                      title: $t('Apps for your own servers'),
                      line: $t(':count apps, databases and game servers', {
                          count: String(apps.length),
                      }),
                      rings,
                      places,
                      current: place,
                      placeholder,
                      search,
                      'onUpdate:search': (value: string) => (search = value),
                      onPick: goTo,
                      onOpen: openApp,
                  }
                : {
                      class: 'mx-auto flex w-full max-w-[1040px] flex-col gap-6 px-6 py-7 max-sm:px-4',
                  }
        "
    >
        <div v-if="!isNew" class="flex flex-col gap-1.5">
            <h1
                class="text-[22px]/7 font-medium tracking-[-0.02em] text-fg-primary"
            >
                {{ $t('Marketplace') }}
            </h1>
            <p
                class="max-w-[640px] text-[13.5px]/[21px] text-pretty text-fg-tertiary"
            >
                {{
                    $t(
                        'Apps to deploy on your machines, and automations that look after them. Share your own, and once it’s reviewed everyone can use it.',
                    )
                }}
            </p>
        </div>

        <div
            v-if="!isNew"
            class="flex flex-wrap items-center gap-x-3 gap-y-2.5"
        >
            <div class="max-w-full [scrollbar-width:none] overflow-x-auto">
                <FilterPills
                    v-model="tab"
                    :options="tabs"
                    :label="$t('Show')"
                />
            </div>
            <span class="grow" />
            <SearchWell
                v-if="tab !== 'yours'"
                v-model="search"
                :placeholder="placeholder"
                :width="280"
                shortcut="/"
                class="max-sm:w-full!"
            />
        </div>

        <!-- Apps, in the new dashboard's window -->
        <template v-if="isNew && tab === 'apps'">
            <template v-if="browsing">
                <AppGrid :apps="front" @open="openApp" />
                <section
                    v-for="shelf in frontShelves"
                    :key="shelf.category"
                    class="border-t border-(--rule) pt-5"
                >
                    <div class="mb-4 flex items-baseline justify-between gap-3">
                        <h2
                            class="text-[16px]/6 font-medium tracking-[-0.02em] text-fg-primary"
                        >
                            {{ $t(shelf.category) }}
                        </h2>
                        <button
                            type="button"
                            class="cursor-pointer text-[13px]/5 text-(--quiet) hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
                            @click="category = shelf.category"
                        >
                            {{
                                $t('See all :count', {
                                    count: String(shelf.apps.length),
                                })
                            }}
                        </button>
                    </div>
                    <AppGrid :apps="shelf.front" @open="openApp" />
                </section>
            </template>
            <template v-else-if="rankedApps.length">
                <ul
                    class="-mx-2.5 -my-2 grid gap-x-3 gap-y-1 @min-[600px]:grid-cols-2 @min-[1080px]:grid-cols-3"
                >
                    <li
                        v-for="app in rankedApps.slice(0, shown)"
                        :key="app.slug"
                    >
                        <button
                            type="button"
                            class="flex h-full w-full cursor-pointer items-start gap-3 rounded-[10px] p-2.5 text-left hover:bg-surface-hover focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                            @click="openApp(app.slug)"
                        >
                            <AppTile :icon="app.icon" :size="40" />
                            <span class="min-w-0">
                                <span
                                    class="block truncate text-[14px]/5 font-medium text-fg-primary"
                                    >{{ app.name }}</span
                                >
                                <span
                                    class="line-clamp-2 text-[12.5px]/[18px] text-fg-tertiary"
                                    >{{ app.description }}</span
                                >
                            </span>
                        </button>
                    </li>
                </ul>
                <DashButton
                    v-if="rankedApps.length > shown"
                    class="self-center"
                    :label="$t('Show more')"
                    @click="shown += 60"
                />
            </template>
            <EmptyNote
                v-else
                :title="$t('No apps match “:query”.', { query: search })"
                clearable
                @clear="
                    search = '';
                    category = 'all';
                "
            />
        </template>

        <!-- Apps -->
        <template v-else-if="tab === 'apps'">
            <div class="max-w-full [scrollbar-width:none] overflow-x-auto">
                <FilterPills
                    v-model="category"
                    :options="categoryPills"
                    :label="$t('Category')"
                />
            </div>

            <template v-if="browsing">
                <section class="flex flex-col gap-2.5">
                    <h2 :class="heading">
                        {{ $t('The ones we’d start with') }}
                    </h2>
                    <ul :class="rowList">
                        <li
                            v-for="app in featuredApps"
                            :key="app.slug"
                            :class="rowItem"
                        >
                            <span
                                class="flex size-9 shrink-0 items-center justify-center rounded-[9px] border-[0.5px] border-edge-card bg-surface-main"
                            >
                                <TemplateLogo :icon="app.icon" :size="20" />
                            </span>
                            <div class="flex min-w-0 flex-1 flex-col">
                                <span
                                    class="text-[13.5px]/5 font-medium text-fg-primary"
                                    >{{ app.name }}</span
                                >
                                <span
                                    class="truncate text-[12.5px]/[18px] text-fg-tertiary"
                                    >{{ app.description }}</span
                                >
                            </div>
                            <span
                                class="shrink-0 text-[12px]/4 text-fg-muted max-sm:hidden"
                                >{{ $t(app.category) }}</span
                            >
                            <DashButton
                                v-if="canDeploy && app.cloudflareUrl"
                                label="Cloudflare"
                                :aria-label="
                                    $t('Deploy :name to Cloudflare', {
                                        name: app.name,
                                    })
                                "
                                :href="app.cloudflareUrl"
                                external
                            />
                            <IconTip
                                v-if="deployBlocked"
                                :label="deployBlocked"
                            >
                                <span>
                                    <DashButton
                                        :label="$t('Deploy')"
                                        disabled
                                    />
                                </span>
                            </IconTip>
                            <DashButton
                                v-else
                                :label="$t('Deploy')"
                                @click="deploy(app)"
                            />
                        </li>
                    </ul>
                </section>

                <section
                    v-for="shelf in shelves"
                    :key="shelf.category"
                    class="flex flex-col gap-2.5"
                >
                    <div class="flex items-baseline justify-between gap-3">
                        <h2 :class="heading">
                            {{ $t(shelf.category) }}
                            <span class="ml-1 font-normal text-fg-muted">{{
                                shelf.apps.length
                            }}</span>
                        </h2>
                        <button
                            v-if="shelf.apps.length > 6"
                            type="button"
                            class="cursor-pointer text-[12.5px]/4 text-fg-tertiary transition-colors hover:text-fg-primary"
                            @click="category = shelf.category"
                        >
                            {{
                                $t('See all :count', {
                                    count: String(shelf.apps.length),
                                })
                            }}
                        </button>
                    </div>
                    <ul :class="rowList">
                        <li
                            v-for="app in shelf.apps.slice(0, 6)"
                            :key="app.slug"
                            :class="rowItem"
                        >
                            <span
                                class="flex size-9 shrink-0 items-center justify-center rounded-[9px] border-[0.5px] border-edge-card bg-surface-main"
                            >
                                <TemplateLogo :icon="app.icon" :size="20" />
                            </span>
                            <div class="flex min-w-0 flex-1 flex-col">
                                <span
                                    class="text-[13.5px]/5 font-medium text-fg-primary"
                                    >{{ app.name }}</span
                                >
                                <span
                                    class="truncate text-[12.5px]/[18px] text-fg-tertiary"
                                    >{{ app.description }}</span
                                >
                            </div>
                            <span
                                v-if="app.fromRepo"
                                class="shrink-0 text-[12px]/4 text-fg-muted max-sm:hidden"
                                >{{ $t('From your repo') }}</span
                            >
                            <DashButton
                                v-if="canDeploy && app.cloudflareUrl"
                                label="Cloudflare"
                                :aria-label="
                                    $t('Deploy :name to Cloudflare', {
                                        name: app.name,
                                    })
                                "
                                :href="app.cloudflareUrl"
                                external
                            />
                            <IconTip
                                v-if="deployBlocked"
                                :label="deployBlocked"
                            >
                                <span>
                                    <DashButton
                                        :label="$t('Deploy')"
                                        disabled
                                    />
                                </span>
                            </IconTip>
                            <DashButton
                                v-else
                                :label="$t('Deploy')"
                                @click="deploy(app)"
                            />
                        </li>
                    </ul>
                </section>
            </template>

            <template v-else>
                <ul v-if="filteredApps.length" :class="rowList">
                    <li
                        v-for="app in filteredApps.slice(0, shown)"
                        :key="app.slug"
                        :class="rowItem"
                    >
                        <span
                            class="flex size-9 shrink-0 items-center justify-center rounded-[9px] border-[0.5px] border-edge-card bg-surface-main"
                        >
                            <TemplateLogo :icon="app.icon" :size="20" />
                        </span>
                        <div class="flex min-w-0 flex-1 flex-col">
                            <span
                                class="text-[13.5px]/5 font-medium text-fg-primary"
                                >{{ app.name }}</span
                            >
                            <span
                                class="truncate text-[12.5px]/[18px] text-fg-tertiary"
                                >{{ app.description }}</span
                            >
                        </div>
                        <span
                            class="shrink-0 text-[12px]/4 text-fg-muted max-sm:hidden"
                            >{{
                                app.fromRepo
                                    ? $t('From your repo')
                                    : $t(app.category)
                            }}</span
                        >
                        <DashButton
                            v-if="canDeploy && app.cloudflareUrl"
                            label="Cloudflare"
                            :aria-label="
                                $t('Deploy :name to Cloudflare', {
                                    name: app.name,
                                })
                            "
                            :href="app.cloudflareUrl"
                            external
                        />
                        <IconTip v-if="deployBlocked" :label="deployBlocked">
                            <span>
                                <DashButton :label="$t('Deploy')" disabled />
                            </span>
                        </IconTip>
                        <DashButton
                            v-else
                            :label="$t('Deploy')"
                            @click="deploy(app)"
                        />
                    </li>
                </ul>
                <p
                    v-else
                    class="dash-box rounded-[12px] border-[0.5px] border-edge-card bg-surface-card px-5 py-8 text-center text-[13px]/5 text-fg-muted"
                >
                    {{ $t('No apps match “:query”.', { query: search }) }}
                </p>
                <DashButton
                    v-if="filteredApps.length > shown"
                    class="self-center"
                    :label="$t('Show more')"
                    @click="shown += 60"
                />
            </template>
        </template>

        <!-- Automations -->
        <template v-else-if="tab === 'automations'">
            <div class="max-w-full [scrollbar-width:none] overflow-x-auto">
                <FilterPills
                    v-model="audience"
                    :options="audiencePills"
                    :label="$t('For')"
                />
            </div>
            <p
                v-if="canDeploy && !canAutomate"
                class="dash-box rounded-[10px] border-[0.5px] border-edge-card bg-surface-card px-4 py-3 text-[13px]/5 text-fg-tertiary"
            >
                {{
                    $t(
                        'Automations run as workflows, which aren’t part of this workspace yet.',
                    )
                }}
            </p>
            <ul v-if="filteredAutomations.length" :class="rowList">
                <li
                    v-for="automation in filteredAutomations"
                    :key="automation.key"
                    class="flex flex-col gap-3 px-4 py-3.5 not-last:border-b-[0.5px] not-last:border-edge-row md:flex-row md:items-center md:gap-5"
                >
                    <div class="flex min-w-0 flex-1 flex-col gap-1">
                        <span class="flex flex-wrap items-baseline gap-x-2">
                            <span
                                class="text-[13.5px]/5 font-medium text-fg-primary"
                                >{{ automation.name }}</span
                            >
                            <span class="text-[12px]/4 text-fg-muted">{{
                                $t(automation.for)
                            }}</span>
                        </span>
                        <span
                            class="text-[12.5px]/[18px] text-pretty text-fg-tertiary"
                            >{{ automation.description }}</span
                        >
                        <span class="mt-1 flex flex-wrap items-center gap-1.5">
                            <span
                                v-for="(step, i) in chips(automation.steps)
                                    .chips"
                                :key="i"
                                class="inline-flex h-6 max-w-[240px] items-center gap-1.5 rounded-[6px] border-[0.5px] border-edge-card bg-surface-main px-2 text-[11.5px]/4 text-fg-secondary"
                            >
                                <span
                                    class="size-1.5 shrink-0 rounded-full"
                                    :style="{ background: accent(step.kind) }"
                                />
                                <span class="truncate">{{ step.title }}</span>
                            </span>
                            <span
                                v-if="chips(automation.steps).more"
                                class="text-[11.5px]/4 text-fg-muted"
                                >{{
                                    $t('+:count more', {
                                        count: String(
                                            chips(automation.steps).more,
                                        ),
                                    })
                                }}</span
                            >
                        </span>
                    </div>
                    <DashButton
                        class="self-start md:self-center"
                        :label="$t('Add to workspace')"
                        :loading="adding === automation.key"
                        :disabled="!canAutomate || adding !== null"
                        @click="addAutomation(automation)"
                    />
                </li>
            </ul>
            <p
                v-else
                class="dash-box rounded-[12px] border-[0.5px] border-edge-card bg-surface-card px-5 py-8 text-center text-[13px]/5 text-fg-muted"
            >
                {{ $t('No automations match “:query”.', { query: search }) }}
            </p>
        </template>

        <!-- Shared by people -->
        <template v-else-if="tab === 'shared'">
            <ul v-if="filteredShared.length" :class="rowList">
                <li
                    v-for="item in filteredShared"
                    :key="item.id"
                    :class="rowItem"
                >
                    <span
                        class="flex size-9 shrink-0 items-center justify-center rounded-[9px] border-[0.5px] border-edge-card bg-surface-main text-fg-tertiary"
                    >
                        <ReIcon
                            :name="item.kind === 'app' ? 'box' : 'hierarchy'"
                            :size="18"
                        />
                    </span>
                    <div class="flex min-w-0 flex-1 flex-col">
                        <span
                            class="text-[13.5px]/5 font-medium text-fg-primary"
                            >{{ item.name }}</span
                        >
                        <span
                            class="truncate text-[12.5px]/[18px] text-fg-tertiary"
                            >{{ item.description }}</span
                        >
                    </div>
                    <span class="shrink-0 text-[12px]/4 text-fg-muted">{{
                        item.kind === 'app'
                            ? (item.source ?? '')
                            : $t('Automation')
                    }}</span>
                </li>
            </ul>
            <div
                v-else
                class="dash-box flex flex-col items-center gap-2 rounded-[12px] border-[0.5px] border-edge-card bg-surface-card px-6 py-12 text-center"
            >
                <p class="text-[14px]/5 font-medium text-fg-primary">
                    {{ $t('Nothing shared yet') }}
                </p>
                <p class="max-w-sm text-[13px]/5 text-fg-tertiary">
                    {{
                        $t(
                            'Apps and automations people share show here once they’re reviewed. Yours could be the first.',
                        )
                    }}
                </p>
                <DashButton
                    v-if="canDeploy"
                    class="mt-2"
                    icon="plus"
                    :label="$t('Share yours')"
                    @click="shareOpen = true"
                />
            </div>
        </template>

        <!-- What this workspace shared -->
        <template v-else>
            <ul :class="rowList">
                <li v-for="item in submissions" :key="item.id" :class="rowItem">
                    <span
                        class="flex size-9 shrink-0 items-center justify-center rounded-[9px] border-[0.5px] border-edge-card bg-surface-main text-fg-tertiary"
                    >
                        <ReIcon
                            :name="item.kind === 'app' ? 'box' : 'hierarchy'"
                            :size="18"
                        />
                    </span>
                    <div class="flex min-w-0 flex-1 flex-col">
                        <span
                            class="text-[13.5px]/5 font-medium text-fg-primary"
                            >{{ item.name }}</span
                        >
                        <span
                            class="truncate text-[12.5px]/[18px] text-fg-tertiary"
                            >{{
                                [item.by, day(item.at)]
                                    .filter(Boolean)
                                    .join(' · ')
                            }}</span
                        >
                        <span
                            v-if="item.note"
                            class="text-[12.5px]/[18px] text-fg-tertiary"
                            >{{ item.note }}</span
                        >
                    </div>
                    <span
                        class="shrink-0 text-[12.5px]/4 font-medium"
                        :class="STATE[item.state ?? 'in_review']?.tone"
                        >{{ STATE[item.state ?? 'in_review']?.label }}</span
                    >
                </li>
            </ul>
        </template>
    </component>

    <!-- Which machine an app goes on -->
    <Dialog v-model:open="picking">
        <DialogContent
            class="ds-modal workspace-panel gap-0 p-0 font-ui text-fg-primary sm:max-w-[440px]"
        >
            <div class="flex flex-col gap-1 px-5 pt-5 pb-3">
                <AppTile
                    v-if="isNew && pickFor"
                    :icon="pickFor.icon"
                    :size="52"
                    class="mb-3"
                />
                <DialogTitle
                    class="text-[16px]/6 font-medium tracking-[-0.01em]"
                    >{{
                        isNew
                            ? (pickFor?.name ?? '')
                            : $t('Deploy :name', { name: pickFor?.name ?? '' })
                    }}</DialogTitle
                >
                <DialogDescription class="text-[13px]/5 text-fg-tertiary">{{
                    isNew
                        ? (pickFor?.description ?? '')
                        : $t('Pick the machine it runs on.')
                }}</DialogDescription>
                <a
                    v-if="isNew && canDeploy && pickFor?.cloudflareUrl"
                    :href="pickFor.cloudflareUrl"
                    target="_blank"
                    rel="noopener"
                    class="mt-1 self-start text-[13px]/5 text-dash-blue hover:underline hover:underline-offset-4"
                    >{{
                        $t('Deploy :name to Cloudflare', { name: pickFor.name })
                    }}</a
                >
            </div>
            <p
                v-if="isNew && machines.length"
                class="px-5 pb-1.5 text-[12.5px]/4 font-medium text-fg-secondary"
            >
                {{ $t('Machine') }}
            </p>
            <div
                v-if="machines.length"
                class="flex max-h-[320px] flex-col gap-0.5 overflow-y-auto px-3 pb-3"
                role="radiogroup"
                :aria-label="$t('Machine')"
            >
                <button
                    v-for="machine in machines"
                    :key="machine.id"
                    type="button"
                    role="radio"
                    :aria-checked="chosen === machine.id"
                    :disabled="!usable(machine)"
                    class="flex h-10 w-full shrink-0 items-center gap-3 rounded-[9px] px-2.5 text-left transition-colors focus-visible:outline-2 focus-visible:outline-(--ds-ring) enabled:cursor-pointer enabled:hover:bg-surface-hover disabled:opacity-50"
                    :class="{
                        'bg-surface-hover ring-[0.5px] ring-edge-strong':
                            chosen === machine.id,
                    }"
                    @click="chosen = machine.id"
                >
                    <span
                        class="flex size-4 shrink-0 items-center justify-center rounded-full border-[1.5px]"
                        :class="
                            chosen === machine.id
                                ? 'border-dash-blue'
                                : 'border-edge-strong'
                        "
                        aria-hidden="true"
                    >
                        <span
                            v-if="chosen === machine.id"
                            class="size-2 rounded-full bg-dash-blue"
                        />
                    </span>
                    <span
                        class="min-w-0 flex-1 truncate text-[13.5px]/5 text-fg-primary"
                        >{{ machine.name }}</span
                    >
                    <span class="shrink-0 text-[12px]/4 text-fg-muted">{{
                        STATE_LABEL[machine.state]
                    }}</span>
                </button>
            </div>
            <div
                class="flex items-center justify-end gap-2 border-t-[0.5px] border-edge-row px-5 py-3"
            >
                <span
                    v-if="isNew && deployBlocked"
                    class="mr-auto text-[12.5px]/4 text-pretty text-fg-muted"
                    >{{ deployBlocked }}</span
                >
                <DashButton :label="$t('Cancel')" @click="picking = false" />
                <DashButton
                    variant="primary"
                    :label="isNew ? $t('Deploy') : $t('Continue')"
                    :loading="loading"
                    :disabled="
                        chosen === null || loading || deployBlocked !== null
                    "
                    @click="proceed"
                />
            </div>
        </DialogContent>
    </Dialog>

    <DeployServiceDialog
        v-if="deploying"
        v-model:open="deployOpen"
        :templates="deploying.templates"
        :machine-id="deploying.machineId"
        :start-with="deploying.slug"
        back-closes
        @deployed="router.reload()"
    />

    <!-- Sharing your own -->
    <Dialog v-model:open="shareOpen">
        <DialogContent
            class="ds-modal workspace-panel gap-0 p-0 font-ui text-fg-primary sm:max-w-[520px]"
        >
            <div class="flex flex-col gap-1.5 px-6 pt-6 pb-4">
                <DialogTitle
                    class="text-[16px]/6 font-medium tracking-[-0.01em]"
                    >{{ $t('Share with the marketplace') }}</DialogTitle
                >
                <DialogDescription class="text-[13px]/5 text-fg-tertiary">{{
                    $t(
                        'Someone at ServerOS looks it over before it’s listed. Until then only your workspace sees it.',
                    )
                }}</DialogDescription>
            </div>
            <form
                class="flex flex-col gap-4 border-t-[0.5px] border-edge-row px-6 py-5"
                @submit.prevent="share"
            >
                <FilterPills
                    v-model="form.kind"
                    :options="kinds"
                    :label="$t('What you’re sharing')"
                    class="self-start"
                />

                <template v-if="form.kind === 'app'">
                    <label class="flex flex-col gap-1.5">
                        <span
                            class="text-[12.5px]/4 font-medium text-fg-secondary"
                            >{{ $t('Name') }}</span
                        >
                        <input
                            v-model="form.name"
                            type="text"
                            maxlength="80"
                            required
                            class="dash-field w-full text-[13px] text-fg-primary outline-none placeholder:text-fg-faint"
                            :placeholder="
                                $t('Like Plausible or a Laravel starter')
                            "
                        />
                        <span
                            v-if="form.errors.name"
                            class="text-[12px]/4 text-status-down"
                            >{{ form.errors.name }}</span
                        >
                    </label>
                    <label class="flex flex-col gap-1.5">
                        <span
                            class="text-[12.5px]/4 font-medium text-fg-secondary"
                            >{{ $t('Repository or image') }}</span
                        >
                        <input
                            v-model="form.source"
                            type="text"
                            maxlength="300"
                            required
                            spellcheck="false"
                            class="dash-field w-full font-ui-mono text-[12.5px] text-fg-primary outline-none placeholder:text-fg-faint"
                            placeholder="https://github.com/you/app"
                        />
                        <span
                            v-if="form.errors.source"
                            class="text-[12px]/4 text-status-down"
                            >{{ form.errors.source }}</span
                        >
                    </label>
                    <label class="flex flex-col gap-1.5">
                        <span
                            class="text-[12.5px]/4 font-medium text-fg-secondary"
                            >{{ $t('Category') }}</span
                        >
                        <FieldSelect
                            v-model="form.category"
                            :options="categoryOptions"
                            :label="$t('Category')"
                            :width="472"
                            align="start"
                        />
                    </label>
                </template>

                <label v-else class="flex flex-col gap-1.5">
                    <span
                        class="text-[12.5px]/4 font-medium text-fg-secondary"
                        >{{ $t('Workflow') }}</span
                    >
                    <FieldSelect
                        v-if="workflows.length"
                        v-model="form.workflow"
                        :options="workflowOptions"
                        :label="$t('Workflow')"
                        :width="472"
                        align="start"
                    />
                    <span v-else class="text-[13px]/5 text-fg-muted">{{
                        $t('Make a workflow first, then share it here.')
                    }}</span>
                    <span
                        v-if="form.errors.workflow"
                        class="text-[12px]/4 text-status-down"
                        >{{ form.errors.workflow }}</span
                    >
                </label>

                <label class="flex flex-col gap-1.5">
                    <span
                        class="text-[12.5px]/4 font-medium text-fg-secondary"
                        >{{ $t('What it does') }}</span
                    >
                    <textarea
                        v-model="form.description"
                        rows="3"
                        maxlength="500"
                        required
                        class="dash-field h-auto! min-h-[76px] w-full resize-none py-2 text-[13px]/5 text-fg-primary outline-none placeholder:text-fg-faint"
                        :placeholder="
                            $t(
                                'A sentence or two people read before they use it.',
                            )
                        "
                    />
                    <span
                        v-if="form.errors.description"
                        class="text-[12px]/4 text-status-down"
                        >{{ form.errors.description }}</span
                    >
                </label>

                <div class="flex justify-end gap-2 pt-1">
                    <DashButton
                        :label="$t('Cancel')"
                        :disabled="form.processing"
                        @click="shareOpen = false"
                    />
                    <DashButton
                        type="submit"
                        variant="primary"
                        :label="$t('Send for review')"
                        :loading="form.processing"
                        :disabled="
                            form.processing ||
                            (form.kind === 'automation' && !workflows.length)
                        "
                    />
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
