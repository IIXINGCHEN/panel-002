<script setup lang="ts">
import { Check } from '@lucide/vue';
import { computed } from 'vue';
import SettingsLine from '@/components/workspace/SettingsLine.vue';
import Tile from '@/components/workspace/Tile.vue';
import { appButtonClasses } from '@/lib/appButton';

export type LicenseOffer = {
    url: string;
    prices: { machines: number; price: number; label: string }[];
};

const props = defineProps<{
    offer: LicenseOffer;
    /** Machines connected to this workspace, to pick a band by. */
    machines?: number;
    /** What to do once it's bought, shown beside the button. */
    then?: string;
}>();

const host = computed(() => {
    try {
        return new URL(props.offer.url).host;
    } catch {
        return props.offer.url;
    }
});
</script>

<template>
    <Tile
        :title="$t('Buy a license')"
        :description="
            $t(
                'Support from the team for people running ServerOS themselves. Paid once a year, on :host.',
                { host },
            )
        "
        :padded="false"
    >
        <div class="ds-tile-rows">
            <SettingsLine :label="$t('What you get')">
                <ul class="flex flex-col gap-1 text-[13px]/5 md:pt-1.5">
                    <li class="flex items-center gap-2">
                        <Check class="size-3.5 shrink-0 text-(--ds-green)" />
                        {{
                            $t(
                                'Priority email support, answered within a working day',
                            )
                        }}
                    </li>
                    <li class="flex items-center gap-2">
                        <Check class="size-3.5 shrink-0 text-(--ds-green)" />
                        {{ $t('A private Slack channel with the team') }}
                    </li>
                </ul>
                <p class="text-[13px]/5 text-(--ds-text-muted)">
                    {{
                        $t(
                            'A license also turns on your own domains, logs in your own database, a status page for every machine and evidence packs.',
                        )
                    }}
                </p>
            </SettingsLine>
            <SettingsLine
                v-if="offer.prices.length > 0"
                :label="$t('Price')"
                :hint="
                    machines === undefined
                        ? undefined
                        : $t('Machines in this workspace: :count', {
                              count: String(machines),
                          })
                "
            >
                <ul class="flex max-w-sm flex-col text-[13px]/5 md:pt-1.5">
                    <li
                        v-for="band in offer.prices"
                        :key="band.machines"
                        class="flex items-center justify-between gap-4 border-b border-(--ds-divider) py-1.5 first:pt-0 last:border-b-0 last:pb-0"
                    >
                        <span>{{
                            $t('Up to :count machines', {
                                count: String(band.machines),
                            })
                        }}</span>
                        <span class="text-(--ds-text-muted) tabular-nums">{{
                            $t(':price a year', { price: band.label })
                        }}</span>
                    </li>
                </ul>
            </SettingsLine>
        </div>

        <template #footer>
            <p v-if="then" class="mr-auto text-[13px]/5 text-(--ds-text-muted)">
                {{ then }}
            </p>
            <a
                :href="offer.url"
                target="_blank"
                rel="noopener"
                :class="appButtonClasses('primary', 'sm')"
                >{{ $t('Get a license') }}</a
            >
        </template>
    </Tile>
</template>
