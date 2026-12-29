<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { ChevronRight } from '@lucide/vue';
import {
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuPortal,
    DropdownMenuSeparator,
    DropdownMenuSub,
    DropdownMenuSubContent,
    DropdownMenuSubTrigger,
} from 'reka-ui';
import { computed } from 'vue';
import type { Component } from 'vue';
import ExtensionSlot from '@/components/ExtensionSlot.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import ReIcon from '@/components/icons/ReIcon.vue';
import logoutFill from '@/components/workspace/account/logout-fill.svg?raw';
import { useAppearance } from '@/composables/useAppearance';
import type { Appearance } from '@/composables/useAppearance';
import { useAssistant } from '@/composables/useAssistant';
import { useWhatsNew } from '@/composables/useWhatsNew';
import { docsUrl } from '@/lib/docs';
import { flagUrl } from '@/lib/flags';
import { changeLocale } from '@/lib/locale';
import { logout } from '@/routes';

// The account menu in the new dashboard: one surface with the same rows as the workspace menu at the
// other end of the sidebar. AccountMenu.vue has the buttons that open it, and the classic menu.

const { inSidebar = false, version = null } = defineProps<{
    /** Opened from the sidebar, which already shows the name, Help and Ask AI. */
    inSidebar?: boolean;
    side: 'top' | 'right' | 'bottom';
    align: 'start' | 'end';
    accountSettings: { href: string; external: boolean };
    billingHref: string | null;
    support: { label: string; path: string } | null;
    version?: string | null;
    themes: readonly { value: Appearance; label: string }[];
    slotParts: Record<string, Component>;
}>();

const page = usePage<{
    locale: string;
    locales: Record<string, string>;
    brand?: { discord?: string | null; roadmap?: string | null };
}>();
const user = computed(() => page.props.auth.user);
const { appearance, updateAppearance } = useAppearance();
const whatsNew = useWhatsNew();
const assistant = useAssistant();

// A build that isn't a release has no number worth showing ("dev").
const release = computed(() =>
    version && /^v\d/.test(version) ? version : null,
);

const links = computed(() =>
    [
        { key: 'docs', label: 'Docs', href: docsUrl(page.props.docsUrl) },
        {
            key: 'discord',
            label: 'Join the Discord',
            href: page.props.brand?.discord,
        },
        {
            key: 'feedback',
            label: 'Feedback',
            href: page.props.feedbackUrl
                ? `${page.props.feedbackUrl.replace(/\/$/, '')}/`
                : null,
        },
    ].filter((link): link is typeof link & { href: string } => !!link.href),
);

const motion =
    'outline-none data-[state=open]:animate-in data-[state=open]:fade-in-0 data-[state=open]:zoom-in-95 data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=closed]:zoom-out-95';
const row =
    'group/row flex h-8 w-full cursor-pointer items-center gap-2.5 rounded-[8px] px-2.5 text-left text-[13.5px]/5 tracking-[-0.01em] text-fg-secondary outline-none select-none data-highlighted:bg-black/[0.045] data-highlighted:text-fg-primary data-[state=open]:bg-black/[0.045] data-[state=open]:text-fg-primary dark:data-highlighted:bg-white/[0.06] dark:data-[state=open]:bg-white/[0.06]';
const icon =
    'flex size-4 shrink-0 text-fg-tertiary transition-colors group-data-highlighted/row:text-fg-secondary group-data-[state=open]/row:text-fg-secondary [&>svg]:size-full';
const chevron = 'size-3.5 shrink-0 text-fg-muted';
const line = '-mx-1 my-1 h-px bg-edge';
</script>

<template>
    <DropdownMenuPortal>
        <DropdownMenuContent
            class="ds-modal z-50 rounded-[12px] p-1 font-ui"
            :class="[
                motion,
                inSidebar
                    ? 'w-[max(14rem,calc(var(--reka-dropdown-menu-trigger-width)+10px))]'
                    : 'w-60',
            ]"
            :side="side"
            :align="align"
            :side-offset="6"
            :align-offset="inSidebar ? -5 : 0"
            :collision-padding="7"
        >
            <div class="flex min-w-0 flex-col px-2.5 py-1.5">
                <span
                    v-if="!inSidebar"
                    class="truncate text-[13.5px]/5 font-medium tracking-[-0.01em] text-fg-primary"
                    >{{ user.name }}</span
                >
                <span
                    class="truncate text-[12.5px]/5 tracking-[-0.005em] text-fg-tertiary"
                    :title="user.email"
                    >{{ user.email }}</span
                >
            </div>

            <DropdownMenuSeparator :class="line" />

            <DropdownMenuItem as-child>
                <component
                    :is="accountSettings.external ? 'a' : Link"
                    :href="accountSettings.href"
                    :prefetch="accountSettings.external ? undefined : true"
                    :class="row"
                >
                    <ReIcon name="user" :size="16" :class="icon" />
                    <span class="min-w-0 flex-1 truncate">{{
                        $t('Account settings')
                    }}</span>
                </component>
            </DropdownMenuItem>
            <DropdownMenuItem v-if="billingHref" as-child>
                <Link :href="billingHref" :class="row">
                    <ReIcon name="card" :size="16" :class="icon" />
                    <span class="min-w-0 flex-1 truncate">{{
                        $t('Billing')
                    }}</span>
                </Link>
            </DropdownMenuItem>
            <ExtensionSlot
                name="workspace/AccountMenu/items"
                :parts="slotParts"
                :row="`${row} gap-2.5!`"
                :icon="`${icon} [&>svg]:text-current!`"
            />

            <DropdownMenuSub>
                <DropdownMenuSubTrigger :class="row">
                    <ReIcon name="moon" :size="16" :class="icon" />
                    <span class="min-w-0 flex-1 truncate">{{
                        $t('Theme')
                    }}</span>
                    <ChevronRight :class="chevron" :stroke-width="1.7" />
                </DropdownMenuSubTrigger>
                <DropdownMenuPortal>
                    <DropdownMenuSubContent
                        class="ds-modal z-50 min-w-40 rounded-[12px] p-1 font-ui"
                        :class="motion"
                        :side-offset="6"
                    >
                        <DropdownMenuItem
                            v-for="theme in themes"
                            :key="theme.value"
                            :class="row"
                            @select="updateAppearance(theme.value)"
                        >
                            <span class="flex-1">{{ theme.label }}</span>
                            <FilledIcon
                                v-if="appearance === theme.value"
                                name="check"
                                :size="14"
                                class="text-fg-primary"
                            />
                        </DropdownMenuItem>
                    </DropdownMenuSubContent>
                </DropdownMenuPortal>
            </DropdownMenuSub>

            <DropdownMenuSub>
                <DropdownMenuSubTrigger :class="row">
                    <ReIcon name="global" :size="16" :class="icon" />
                    <span class="min-w-0 flex-1 truncate">{{
                        $t('Language')
                    }}</span>
                    <ChevronRight :class="chevron" :stroke-width="1.7" />
                </DropdownMenuSubTrigger>
                <DropdownMenuPortal>
                    <DropdownMenuSubContent
                        class="ds-modal z-50 min-w-44 rounded-[12px] p-1 font-ui"
                        :class="motion"
                        :side-offset="6"
                    >
                        <DropdownMenuItem
                            v-for="(name, code) in page.props.locales"
                            :key="code"
                            :class="row"
                            @select="
                                page.props.locale !== code && changeLocale(code)
                            "
                        >
                            <img
                                :src="flagUrl(code)"
                                alt=""
                                class="h-2.5 w-3.75 shrink-0 rounded-[2px] object-cover"
                            />
                            <span class="flex-1">{{ name }}</span>
                            <FilledIcon
                                v-if="page.props.locale === code"
                                name="check"
                                :size="14"
                                class="text-fg-primary"
                            />
                        </DropdownMenuItem>
                    </DropdownMenuSubContent>
                </DropdownMenuPortal>
            </DropdownMenuSub>

            <DropdownMenuSub>
                <DropdownMenuSubTrigger :class="row">
                    <ReIcon name="book-open" :size="16" :class="icon" />
                    <span class="min-w-0 flex-1 truncate">{{
                        $t('Docs and updates')
                    }}</span>
                    <span
                        v-if="whatsNew.unread.value"
                        class="text-[12px]/4 text-fg-muted tabular-nums"
                        :aria-label="$t('New updates')"
                        >{{
                            whatsNew.unread.value > 9
                                ? '9+'
                                : whatsNew.unread.value
                        }}</span
                    >
                    <ChevronRight :class="chevron" :stroke-width="1.7" />
                </DropdownMenuSubTrigger>
                <DropdownMenuPortal>
                    <DropdownMenuSubContent
                        class="ds-modal z-50 min-w-48 rounded-[12px] p-1 font-ui"
                        :class="motion"
                        :side-offset="6"
                    >
                        <DropdownMenuItem
                            v-if="!inSidebar && page.props.workspace"
                            :class="row"
                            @select="assistant.toggle()"
                        >
                            <span class="flex-1">{{ $t('Ask AI') }}</span>
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            v-if="!inSidebar && page.props.workspace && support"
                            as-child
                        >
                            <Link :href="support.path" :class="row">
                                <span class="flex-1">{{ support.label }}</span>
                            </Link>
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            :class="row"
                            @select="whatsNew.show()"
                        >
                            <span class="flex-1">{{ $t('What’s new') }}</span>
                            <span
                                v-if="whatsNew.unread.value || release"
                                class="max-w-28 truncate text-[12px]/4 text-fg-muted tabular-nums"
                                >{{
                                    whatsNew.unread.value
                                        ? whatsNew.unread.value > 9
                                            ? '9+'
                                            : whatsNew.unread.value
                                        : release
                                }}</span
                            >
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            v-for="link in links"
                            :key="link.key"
                            as-child
                        >
                            <a
                                :href="link.href"
                                target="_blank"
                                rel="noopener"
                                :class="row"
                            >
                                <span class="flex-1">{{ $t(link.label) }}</span>
                            </a>
                        </DropdownMenuItem>
                    </DropdownMenuSubContent>
                </DropdownMenuPortal>
            </DropdownMenuSub>

            <DropdownMenuItem v-if="page.props.brand?.roadmap" as-child>
                <a
                    :href="page.props.brand.roadmap"
                    target="_blank"
                    rel="noopener"
                    :class="row"
                >
                    <ReIcon name="signpost" :size="16" :class="icon" />
                    <span class="min-w-0 flex-1 truncate">{{
                        $t('Roadmap')
                    }}</span>
                </a>
            </DropdownMenuItem>

            <DropdownMenuSeparator :class="line" />

            <DropdownMenuItem as-child>
                <Link
                    :href="logout()"
                    as="button"
                    :class="row"
                    data-test="logout-button"
                    @click="router.flushAll()"
                >
                    <span
                        :class="icon"
                        aria-hidden="true"
                        v-html="logoutFill"
                    />
                    <span class="min-w-0 flex-1 truncate">{{
                        $t('Log out')
                    }}</span>
                </Link>
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenuPortal>
</template>
