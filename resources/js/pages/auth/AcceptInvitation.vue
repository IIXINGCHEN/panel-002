<script setup lang="ts">
import { LoaderCircle } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { Form, Head, Link, setLayoutProps } from '@inertiajs/vue3';
import { computed, watchEffect } from 'vue';
import { dashboard, logout } from '@/routes';
import { accept } from '@/routes/invitations';

type Props = {
    token: string;
    status: 'valid' | 'invalid' | 'expired' | 'wrong-account';
    invitation: {
        email: string;
        role: string;
        workspace: string;
        host: string;
        invitedBy: string | null;
    } | null;
};

const props = defineProps<Props>();

const title = computed(() => {
    switch (props.status) {
        case 'valid':
            return trans('Join :workspace', {
                workspace: String(props.invitation?.workspace),
            });
        case 'expired':
            return trans('This invite has expired');
        case 'wrong-account':
            return trans('This invite is for someone else');
        default:
            return trans('This invite isn’t valid');
    }
});

const description = computed(() => {
    const invitation = props.invitation;
    switch (props.status) {
        case 'valid':
            return invitation
                ? `${trans(':value invited you to', { value: invitation.invitedBy ?? trans('Someone') })} ${invitation.host} ${trans('as :value :role.', { value: invitation.role === 'Admin' ? 'an' : 'a', role: invitation.role })}`
                : '';
        case 'wrong-account':
            return invitation
                ? `${trans('It was sent to')} ${invitation.email}${trans('. Sign in with that email to accept it.')}`
                : '';
        case 'expired':
            return trans('Ask someone in :value to send a new one.', {
                value: invitation?.workspace ?? trans('the workspace'),
            });
        default:
            return trans('It may have been revoked or already used.');
    }
});

watchEffect(() =>
    setLayoutProps({ title: title.value, description: description.value }),
);
</script>

<template>
    <Head :title="title" />

    <Form
        v-if="status === 'valid'"
        v-bind="accept.form(token)"
        v-slot="{ processing }"
    >
        <button
            type="submit"
            class="au-btn au-btn-primary"
            :disabled="processing"
        >
            <LoaderCircle v-if="processing" class="size-4 animate-spin" />
            {{ $t('Accept invite') + ' ' }}
        </button>
    </Form>

    <Link
        v-else-if="status === 'wrong-account'"
        :href="logout()"
        as="button"
        class="au-btn au-btn-secondary"
    >
        {{ $t('Sign out') }}
    </Link>

    <p class="au-foot">
        <Link :href="dashboard()" class="au-link">{{
            $t('Go to your workspace')
        }}</Link>
    </p>
</template>
