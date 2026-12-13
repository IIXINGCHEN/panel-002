<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import AppButton from '@/components/workspace/AppButton.vue';
import Tile from '@/components/workspace/Tile.vue';
import { timeAgo } from '@/lib/timeAgo';
import { onWorkspace } from '@/lib/workspaceRoute';
import accountRoutes from '@/routes/workspace/accounts';

export type WaitingAccount = {
    id: number;
    name: string;
    email: string;
    createdAt: string | null;
};

// For whoever installed the panel: accounts that never verified their email, to verify by hand
// when the panel can't send mail (or their mail never came).
const props = defineProps<{
    workspaceSlug: string;
    accounts: WaitingAccount[];
}>();

const busy = ref<number | null>(null);

function verify(account: WaitingAccount): void {
    busy.value = account.id;
    router.post(
        onWorkspace(
            accountRoutes.verify({
                workspace: props.workspaceSlug,
                user: account.id,
            }),
        ).url,
        {},
        { preserveScroll: true, onFinish: () => (busy.value = null) },
    );
}
</script>

<template>
    <Tile
        id="waiting-accounts"
        :title="$t('Accounts waiting on their email')"
        :description="
            $t(
                'They signed up but haven’t verified their email, so they can’t get in yet. If this panel can’t send email, or theirs never came, verify them here.',
            )
        "
        icon="user-fill"
        :padded="false"
    >
        <ul class="flex flex-col">
            <li
                v-for="account in accounts"
                :key="account.id"
                class="flex items-center gap-3 px-4 py-3 not-last:border-b-[0.5px] not-last:border-(--ds-divider)"
            >
                <div class="flex min-w-0 flex-1 flex-col">
                    <span class="truncate text-[13px]/5 font-medium">{{
                        account.name
                    }}</span>
                    <span
                        class="truncate text-[12.5px]/[18px] text-(--ds-text-muted)"
                        >{{ account.email
                        }}<template v-if="account.createdAt">{{
                            ' · ' +
                            $t('signed up :when', {
                                when: timeAgo(account.createdAt),
                            })
                        }}</template></span
                    >
                </div>
                <AppButton
                    size="sm"
                    :disabled="busy !== null"
                    @click="verify(account)"
                >
                    {{ $t('Verify') }}
                </AppButton>
            </li>
        </ul>
    </Tile>
</template>
