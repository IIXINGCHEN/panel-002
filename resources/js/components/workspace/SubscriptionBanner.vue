<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { Check, X } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { SolarCopy as Copy } from '@/lib/solarIcons';
import { computed, ref } from 'vue';
import {
    dismissSubscriptionNotice,
    useSubscriptionNotice,
} from '@/composables/useSubscriptionNotice';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import { useUpgradeLink } from '@/composables/useUpgradeLink';
import { appButtonClasses } from '@/lib/appButton';
import type { Workspace, WorkspaceAccess } from '@/types';

const page = usePage<{
    workspace: Workspace;
    workspaceAccess: WorkspaceAccess | null;
}>();

const message = useSubscriptionNotice();
// The new dashboard: the notice sits on the ground like the top bar, with the site's pixels.
const { isNew } = useDashboardDesign();
const upgrade = useUpgradeLink();

const copied = ref(false);

async function copyCode(code: string): Promise<void> {
    try {
        await navigator.clipboard.writeText(code);
        copied.value = true;
        setTimeout(() => (copied.value = false), 1600);
    } catch {}
}

const billingHref = computed(() => {
    if (message.value?.href) return message.value.href;
    if (!upgrade.value) return null;
    const url = upgrade.value.href;

    return message.value?.choose
        ? `${url}?choose=${message.value.choose}`
        : url;
});

const hideLabel = computed(
    () =>
        message.value?.dismissLabel ??
        (message.value?.dismiss ? trans('Hide') : trans('Hide until tomorrow')),
);

const canManageBilling = computed(
    () =>
        page.props.workspaceAccess?.permissions.includes('manage-billing') ??
        false,
);
</script>

<template>
    <div
        v-if="message"
        class="flex min-h-11 shrink-0 flex-wrap items-center justify-center gap-x-3 gap-y-1 px-4 py-1.5 font-ui text-[13px]/5"
        :class="
            isNew
                ? 'border-b-[0.5px] border-edge-strong/60 bg-surface-ground text-fg-secondary'
                : message.tone === 'brand'
                  ? 'bg-[linear-gradient(90deg,#1621D1,#2B45E3)] text-white'
                  : message.tone === 'urgent'
                    ? 'bg-(--ds-amber-bg) text-(--ds-amber-strong)'
                    : 'bg-(--ds-panel) text-(--ds-text-secondary)'
        "
        :style="
            message.image && !isNew
                ? {
                      backgroundImage: `linear-gradient(rgb(10 16 110 / .35), rgb(10 16 110 / .35)), url(${message.image})`,
                      backgroundSize: 'cover',
                      backgroundPosition: 'center 62%',
                  }
                : undefined
        "
        role="status"
    >
        <span v-if="isNew" class="flex shrink-0 gap-[3px]" aria-hidden="true">
            <i class="size-[5px] rounded-[1px] bg-[#ff7cc4]" />
            <i class="size-[5px] rounded-[1px] bg-[#b072ff]" />
            <i class="size-[5px] rounded-[1px] bg-[#5fa6ff]" />
        </span>
        <span>{{ message.text }}</span>
        <span
            v-if="message.promo && canManageBilling"
            class="inline-flex flex-wrap items-center gap-1.5"
        >
            {{ ' ' + $t('Use') }}
            <button
                type="button"
                class="inline-flex cursor-pointer items-center gap-1 rounded-[5px] border border-(--ds-border) bg-(--ds-panel) px-1.5 py-px font-ui-mono text-[12px]/4.5 font-medium text-(--ds-text) transition-colors hover:bg-(--ds-hover) focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
                :aria-label="
                    copied
                        ? $t('Code copied')
                        : $t('Copy the code :code', {
                              code: String(message.promo.code),
                          })
                "
                @click="copyCode(message.promo.code)"
            >
                {{ message.promo.code }}
                <Check v-if="copied" class="size-3" :stroke-width="2.4" />
                <Copy v-else class="size-3 opacity-60" :stroke-width="2" />
            </button>
            {{ $t('for :offer.', { offer: message.promo.offer }) + ' ' }}
        </span>
        <a
            v-if="message.external && message.href"
            :href="message.href"
            :target="message.newTab ? '_blank' : undefined"
            :rel="message.newTab ? 'noopener' : undefined"
            :class="
                isNew || message.tone !== 'brand'
                    ? appButtonClasses('primary', 'sm')
                    : 'inline-flex h-7 items-center rounded-md bg-white px-2.5 text-[13px] font-medium text-[#1621D1] shadow-[0_1px_2px_rgb(0_0_0/.2)] transition-colors hover:bg-white/90 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white'
            "
        >
            {{ message.action }}
        </a>
        <Link
            v-else-if="billingHref && (canManageBilling || message.href)"
            :href="billingHref"
            :class="
                appButtonClasses(
                    isNew || message.tone === 'urgent'
                        ? 'primary'
                        : 'secondary',
                    'sm',
                )
            "
        >
            {{ message.action }}
        </Link>
        <span v-else-if="!canManageBilling" class="text-(--ds-text-muted)">
            {{ ' ' + $t('Ask your workspace owner to update billing.') + ' ' }}
        </span>
        <button
            v-if="message.dismissible"
            type="button"
            class="flex size-6 cursor-pointer items-center justify-center rounded-md text-(--ds-text-faint) transition-colors hover:bg-(--ds-hover) hover:text-(--ds-text) focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
            :aria-label="hideLabel"
            :title="hideLabel"
            @click="
                message.dismiss
                    ? message.dismiss()
                    : dismissSubscriptionNotice(page.props.workspace.id)
            "
        >
            <X class="size-3.5" :stroke-width="2" />
        </button>
    </div>
</template>
