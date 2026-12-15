<script setup lang="ts">
import AuthLayout from '@/layouts/auth/AuthPanelLayout.vue';

const {
    title = '',
    description = '',
    terms = false,
} = defineProps<{
    title?: string;
    description?: string;
    terms?: boolean;
}>();
</script>

<template>
    <AuthLayout :title="title" :description="description" :terms="terms">
        <slot />
    </AuthLayout>
</template>
