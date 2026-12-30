<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import type { Component } from 'vue';
import { computed } from 'vue';
import {
    SolarLayoutDashboard as LayoutDashboard,
    SolarPalette as Palette,
} from '@/lib/solarIcons';
import ExtensionSlot from '@/components/ExtensionSlot.vue';
import Tile from '@/components/workspace/Tile.vue';
import { useAppearance } from '@/composables/useAppearance';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import { forcedAppearance } from '@/lib/workspaceTheme';
import type { WorkspaceTheme } from '@/lib/workspaceTheme';
import type { Auth } from '@/types';

const { appearance, updateAppearance } = useAppearance();
const { design, setDesign } = useDashboardDesign();
const props = defineProps<{ classicAvailable: boolean }>();
const page = usePage<{
    auth: Auth;
    workspaceTheme?: WorkspaceTheme | null;
}>();
// The original is only offered to someone on it, or who we moved off it: switching away yourself is for good.
const designs = computed(() => [
    { value: 'new' as const, label: 'New' },
    ...(props.classicAvailable
        ? [{ value: 'classic' as const, label: 'Classic' }]
        : []),
    ...(design.value === 'original' ||
    page.props.auth.user.moved_to_new_dashboard_at
        ? [{ value: 'original' as const, label: 'Original' }]
        : []),
]);
const forced = computed(() =>
    forcedAppearance(page.props.workspaceTheme?.css ?? null),
);

// Sections a package adds at the end of the page, with props it adds through pagePropsFor.
const slotParts = import.meta.glob<Component>(
    '../../../../../vendor/serveroshq/*/resources/js/slots/workspace/settings/Appearance/**/*.vue',
    { eager: true, import: 'default' },
);
</script>

<template>
    <Head :title="$t('Appearance')" />

    <div class="flex flex-col">
        <Tile
            id="dashboard-design"
            :title="$t('Dashboard')"
            :description="
                $t(
                    'The new dashboard puts each page on its own panel, with search at the top. You can switch back at any time, and only you see the change.',
                )
            "
            :icon="LayoutDashboard"
        >
            <div
                class="ds-segments self-start"
                role="group"
                :aria-label="$t('Dashboard')"
            >
                <button
                    v-for="{ value, label } in designs"
                    :key="value"
                    type="button"
                    class="cursor-pointer"
                    :aria-pressed="design === value"
                    @click="setDesign(value)"
                >
                    {{ $t(label) }}
                </button>
            </div>
        </Tile>

        <Tile
            id="appearance"
            :title="$t('Theme')"
            :description="
                $t('How the dashboard looks for you, on every device.')
            "
            :icon="Palette"
        >
            <div class="flex flex-col gap-6">
                <div class="flex flex-col gap-2">
                    <div
                        class="ds-segments self-start"
                        role="group"
                        :aria-label="$t('Theme')"
                    >
                        <button
                            v-for="[value, label] in [
                                ['light', 'Light'],
                                ['dark', 'Dark'],
                                ['system', 'System'],
                            ] as const"
                            :key="value"
                            type="button"
                            class="cursor-pointer"
                            :aria-pressed="appearance === value"
                            @click="updateAppearance(value)"
                        >
                            {{ $t(label) }}
                        </button>
                    </div>
                    <span
                        v-if="forced"
                        class="text-xs/4 text-(--ds-text-muted)"
                    >
                        {{
                            forced === 'dark'
                                ? $t(
                                      'This workspace’s theme is made for dark mode, so the dashboard stays dark here.',
                                  )
                                : $t(
                                      'This workspace’s theme is made for light mode, so the dashboard stays light here.',
                                  )
                        }}
                    </span>
                </div>
            </div>
        </Tile>

        <ExtensionSlot
            name="workspace/settings/Appearance/end"
            :parts="slotParts"
        />
    </div>
</template>
