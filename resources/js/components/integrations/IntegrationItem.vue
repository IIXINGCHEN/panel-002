<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import IntegrationItemBody from '@/components/integrations/IntegrationItemBody.vue';
import IntegrationLogo from '@/components/integrations/IntegrationLogo.vue';
import type { Integration } from '@/components/integrations/integrations';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { workspacePath } from '@/lib/workspaceRoute';

/** One integration, or one connected account: pressing it connects it or opens it. */
const {
    integration = null,
    href = undefined,
    pressable = false,
    failing = false,
    logo = null,
    initials = null,
} = defineProps<{
    name: string;
    line: string;
    logo?: string | null;
    initials?: string | null;
    integration?: Integration | null;
    href?: string;
    pressable?: boolean;
    failing?: boolean;
}>();

defineEmits<{ act: [] }>();

const action = computed(() => integration?.action ?? null);
const accounts = computed(() => action.value?.accounts ?? []);
const link = computed(() => {
    const path =
        href ?? (action.value?.unavailable ? undefined : action.value?.href);

    return path ? workspacePath(path) : undefined;
});
const state = computed<{ label: string; tone: string } | null>(() => {
    if (failing || integration?.attention) {
        return { label: trans('Needs attention'), tone: 'text-status-down' };
    }
    if (integration?.connected) {
        return { label: trans('Connected'), tone: 'text-status-live' };
    }

    return null;
});

const shape =
    'flex size-full min-w-0 flex-col items-start px-[17px] pt-[18px] pb-[22px] text-left';
const press =
    'cursor-pointer hover:bg-(--press) focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)';
</script>

<template>
    <li class="min-w-0 border-r border-b border-(--rule)">
        <DropdownMenu v-if="accounts.length">
            <DropdownMenuTrigger as-child>
                <button type="button" :class="[shape, press]">
                    <IntegrationItemBody
                        :name="name"
                        :line="line"
                        :logo="logo"
                        :initials="initials"
                        :state="state"
                    />
                </button>
            </DropdownMenuTrigger>
            <DropdownMenuContent class="ds-modal min-w-52 font-ui" align="end">
                <DropdownMenuItem
                    v-for="account in accounts"
                    :key="account.id"
                    as-child
                >
                    <Link :href="workspacePath(account.href)">
                        <IntegrationLogo :logo="logo" small />
                        {{ account.label }}
                    </Link>
                </DropdownMenuItem>
                <DropdownMenuSeparator />
                <DropdownMenuItem @select="$emit('act')">
                    <FilledIcon name="plus-fill" />
                    {{ $t('Connect another') }}
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
        <Link v-else-if="link" :href="link" :class="[shape, press]">
            <IntegrationItemBody
                :name="name"
                :line="line"
                :logo="logo"
                :initials="initials"
                :state="state"
            />
        </Link>
        <component
            :is="pressable || action ? 'button' : 'div'"
            v-else
            :type="pressable || action ? 'button' : undefined"
            :aria-haspopup="pressable || action ? 'dialog' : undefined"
            :class="[shape, (pressable || action) && press]"
            @click="pressable || action ? $emit('act') : undefined"
        >
            <IntegrationItemBody
                :name="name"
                :line="line"
                :logo="logo"
                :initials="initials"
                :state="state"
            />
        </component>
    </li>
</template>
