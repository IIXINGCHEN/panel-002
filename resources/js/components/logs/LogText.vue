<script setup lang="ts">
import { computed } from 'vue';
import { tokens } from '@/components/logs/lines';

/** What a line says, with its names, numbers and quoted text in a colour of their own. */
const { text, search = null } = defineProps<{
    text: string;
    search?: string | null;
}>();

const list = computed(() => tokens(text, search));
</script>

<template>
    <template v-for="(token, i) in list" :key="i"
        ><mark v-if="token.kind === 'match'" class="log-match">{{
            token.text
        }}</mark
        ><span
            v-else-if="token.kind !== 'plain'"
            :class="`log-${token.kind}`"
            >{{ token.text }}</span
        ><template v-else>{{ token.text }}</template></template
    >
</template>
