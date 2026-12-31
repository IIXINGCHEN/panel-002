<script setup lang="ts">
import { onMounted, ref } from 'vue';
import Tile from '@/components/workspace/Tile.vue';
import { SolarLayoutGrid as LayoutGrid } from '@/lib/solarIcons';
import { inNativeApp } from '@/native/bridge';

// Settings › Profile, in the ServerOS app on an iPhone: how to put its widgets on the home screen,
// which only the phone itself can do (mobile/ios/Widgets).

const native = ref(false);

onMounted(() => {
    native.value = inNativeApp() && /iPhone/.test(navigator.userAgent);
});
</script>

<template>
    <Tile
        v-if="native"
        id="phone-widgets"
        :title="$t('Widgets on this phone')"
        :description="
            $t(
                'See your machines, monitors and deploys on your home screen, without opening the app.',
            )
        "
        :icon="LayoutGrid"
    >
        <dl class="flex flex-col gap-4">
            <div class="flex flex-col">
                <dt class="text-[13px]/5 font-medium">
                    {{ $t('Add a widget') }}
                </dt>
                <dd class="text-xs/4 text-(--ds-text-muted)">
                    {{
                        $t(
                            'Hold an empty spot on your home screen, press Edit, then Add Widget, and search for ServerOS.',
                        )
                    }}
                </dd>
            </div>
            <div class="flex flex-col">
                <dt class="text-[13px]/5 font-medium">
                    {{ $t('Change what it shows') }}
                </dt>
                <dd class="text-xs/4 text-(--ds-text-muted)">
                    {{
                        $t(
                            'Hold the widget and press Edit Widget. The one called Your own takes any numbers you pick, with a name and colour.',
                        )
                    }}
                </dd>
            </div>
        </dl>
    </Tile>
</template>
