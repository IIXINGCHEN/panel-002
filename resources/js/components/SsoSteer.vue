<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { KeyRound } from '@lucide/vue';
import { computed } from 'vue';
import { appButtonClasses } from '@/lib/appButton';

const page = usePage<{
    ssoSteer?: { workspace: string; url: string } | null;
}>();
const ssoSteer = computed(() => page.props.ssoSteer ?? null);
</script>

<template>
    <div
        v-if="ssoSteer"
        class="mb-4 flex flex-col gap-2.5 rounded-lg border border-(--ds-border) px-3.5 py-3 text-center"
    >
        <p class="text-[13px]/5 text-(--ds-text-secondary)">
            {{
                $t('Sign in with your :workspace account instead.', {
                    workspace: ssoSteer.workspace,
                })
            }}
        </p>
        <a
            :href="page.props.nativeApp ? '/app/sign-in/browser' : ssoSteer.url"
            :class="appButtonClasses('primary', 'md', 'w-full')"
        >
            <KeyRound class="size-4" :stroke-width="1.75" />
            {{ $t('Continue with SSO') }}
        </a>
    </div>
</template>
