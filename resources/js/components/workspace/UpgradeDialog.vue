<script setup lang="ts">
import { useUpgradeLink } from '@/composables/useUpgradeLink';
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import AppButton from '@/components/workspace/AppButton.vue';
import { monthlyPrice, planNames, planRows } from '@/lib/planLocks';
import type { LockedPlan, PlanKey, Pricing } from '@/lib/planLocks';
import type { Workspace } from '@/types';

const upgrade = useUpgradeLink();

const open = defineModel<boolean>('open', { default: false });

const { feature, plan = 'pro' } = defineProps<{
    feature: string;
    plan?: LockedPlan;
}>();

const page = usePage<{ workspace: Workspace; pricing?: Pricing | null }>();
const current = computed<PlanKey | null>(() => {
    const value = page.props.workspace.billing.plan;
    return value === 'starter' || value === 'pro' || value === 'business'
        ? value
        : null;
});
// Plans aren't sold in the app, so there it only says what the feature comes with.
const inApp = page.props.nativeApp === true;
const price = computed(() =>
    inApp ? null : monthlyPrice(page.props.pricing, plan),
);
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-md"
        >
            <div class="flex flex-col gap-1 px-5 pt-5 pb-4">
                <DialogTitle class="text-base/6 font-semibold">
                    {{
                        inApp
                            ? planNames[plan]
                            : $t('Upgrade to :value', {
                                  value: planNames[plan],
                              })
                    }}
                </DialogTitle>
                <DialogDescription class="text-[13px]/5 text-(--ds-text-muted)">
                    {{
                        (price
                            ? $t(
                                  ':feature come with :valueValue, :value2 a month.',
                                  {
                                      feature,
                                      valueValue: planNames[plan],
                                      value2: price,
                                  },
                              )
                            : $t(':feature come with :value', {
                                  feature,
                                  value: planNames[plan],
                              }) + '.') + ' '
                    }}
                </DialogDescription>
            </div>

            <table
                v-if="!inApp"
                class="w-full border-y border-(--ds-divider) text-[13px]/5"
            >
                <thead>
                    <tr class="text-xs/4 text-(--ds-text-muted)">
                        <th class="px-5 py-2 text-left font-normal"></th>
                        <th
                            v-if="current"
                            class="px-3 py-2 text-left font-normal"
                        >
                            {{
                                $t(':value (now)', {
                                    value: planNames[current],
                                }) + ' '
                            }}
                        </th>
                        <th
                            class="px-5 py-2 text-left font-medium text-(--ds-text)"
                        >
                            {{ planNames[plan] }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="row in planRows"
                        :key="row.label"
                        class="border-t border-(--ds-divider)"
                    >
                        <td class="px-5 py-2 text-(--ds-text-muted)">
                            {{ row.label }}
                        </td>
                        <td
                            v-if="current"
                            class="px-3 py-2 text-(--ds-text-secondary)"
                        >
                            {{ row.values[current] }}
                        </td>
                        <td
                            class="px-5 py-2"
                            :class="
                                current &&
                                row.values[current] !== row.values[plan]
                                    ? 'font-medium text-(--ds-text)'
                                    : 'text-(--ds-text-secondary)'
                            "
                        >
                            {{ row.values[plan] }}
                        </td>
                    </tr>
                </tbody>
            </table>

            <div class="flex items-center justify-between gap-3 px-5 py-4">
                <span v-if="!inApp" class="text-xs/4 text-(--ds-text-muted)">
                    {{
                        ' ' +
                        $t('Already paying? You’re charged the difference.') +
                        ' '
                    }}
                </span>
                <div class="ml-auto flex gap-2">
                    <AppButton variant="quiet" @click="open = false">
                        {{ ' ' + $t('Not now') + ' ' }}
                    </AppButton>
                    <AppButton
                        v-if="upgrade"
                        variant="primary"
                        :href="upgrade.href"
                    >
                        {{ ' ' + $t('Upgrade') + ' ' }}
                    </AppButton>
                </div>
            </div>
        </DialogContent>
    </Dialog>
</template>
