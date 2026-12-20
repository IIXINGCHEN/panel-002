<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import PasswordStrength from '@/components/PasswordStrength.vue';
import { Form, Head, Link, setLayoutProps } from '@inertiajs/vue3';
import { ArrowLeft, LoaderCircle } from '@lucide/vue';
import { ref, useTemplateRef } from 'vue';
import PasswordInput from '@/components/PasswordInput.vue';
import OAuthButtons from '@/components/OAuthButtons.vue';
import { track } from '@/lib/analytics';
import { shake } from '@/lib/shake';
import TurnstileWidget from '@/components/TurnstileWidget.vue';
import WorkspaceSlugInput from '@/components/WorkspaceSlugInput.vue';
import { login } from '@/routes';
import { store } from '@/routes/register';

const props = defineProps<{
    passwordRules: string;
    workspaceDomain: string;
    oauthProviders: string[];
    googleClientId?: string | null;
    turnstileSiteKey: string | null;
    selfHosted?: boolean;
    inviteOnly?: boolean;
}>();

defineOptions({
    layout: {
        title: trans('Create your account'),
        description: trans('Run every server from one place.'),
        terms: true,
    },
});

if (props.selfHosted) {
    setLayoutProps({
        title: trans('Create your account'),
        description: props.inviteOnly
            ? trans(
                  'This panel is invite only. Use the email your invite went to.',
              )
            : trans('Your own ServerOS panel. No card, no trial.'),
        terms: true,
    });
}

const step = ref<1 | 2>(1);
const firstStep = ref<HTMLElement | null>(null);

const local = ref<{ name?: string; email?: string }>({});

function next(): void {
    const name = firstStep.value?.querySelector<HTMLInputElement>('#name');
    const email = firstStep.value?.querySelector<HTMLInputElement>('#email');
    const errors: { name?: string; email?: string } = {};

    if (!name?.value.trim()) errors.name = trans('Tell us your name.');
    if (!email?.value.trim())
        errors.email = trans('We need your email address.');
    else if (!email.validity.valid)
        errors.email = trans('That doesn’t look like an email address.');

    local.value = errors;
    const first = errors.name ? name : errors.email ? email : null;
    if (first) {
        shake(first);
        return;
    }
    step.value = 2;
    track('signup_step_completed', { step: 1 });
}

function clear(field: 'name' | 'email'): void {
    if (local.value[field])
        local.value = { ...local.value, [field]: undefined };
}

const turnstile =
    useTemplateRef<InstanceType<typeof TurnstileWidget>>('turnstile');

function onError(errors: Record<string, string>): void {
    track('signup_failed', { fields: Object.keys(errors) });
    if (errors.name || errors.email) step.value = 1;
    turnstile.value?.reset();
}

const password = ref('');
function onPassword(event: Event): void {
    password.value = (event.target as HTMLInputElement).value;
}
</script>

<template>
    <Head :title="$t('Create account')" />

    <Form
        v-bind="store.form()"
        :reset-on-success="['password', 'password_confirmation']"
        @error="onError"
        @start="track('signup_submitted')"
        novalidate
        v-slot="{ errors, processing }"
    >
        <div v-show="step === 1" ref="firstStep" class="flex flex-col gap-3">
            <div>
                <label for="name" class="sr-only">{{ $t('Your name') }}</label>
                <input
                    id="name"
                    type="text"
                    name="name"
                    class="au-field"
                    required
                    autocomplete="name"
                    :placeholder="$t('Your name')"
                    :aria-invalid="!!(local.name || errors.name)"
                    @input="clear('name')"
                    @keydown.enter.prevent="next"
                />
                <p v-if="local.name ?? errors.name" class="au-error">
                    {{ local.name ?? errors.name }}
                </p>
            </div>

            <div>
                <label for="email" class="sr-only">{{
                    $t('Email address')
                }}</label>
                <input
                    id="email"
                    type="email"
                    name="email"
                    class="au-field"
                    required
                    autocomplete="email"
                    autocapitalize="off"
                    spellcheck="false"
                    :placeholder="$t('you@company.com')"
                    :aria-invalid="!!(local.email || errors.email)"
                    @input="clear('email')"
                    @keydown.enter.prevent="next"
                />
                <p v-if="local.email ?? errors.email" class="au-error">
                    {{ local.email ?? errors.email }}
                </p>
            </div>

            <button type="button" class="au-btn au-btn-primary" @click="next">
                {{ $t('Continue with email') }}
            </button>
        </div>

        <div v-show="step === 2" class="cs-rise flex flex-col gap-3">
            <div>
                <label for="password" class="sr-only">{{
                    $t('Password')
                }}</label>
                <PasswordInput
                    id="password"
                    required
                    autocomplete="new-password"
                    name="password"
                    @input="onPassword"
                    :placeholder="$t('Password')"
                    :passwordrules="passwordRules"
                    :aria-invalid="!!errors.password"
                />
                <p v-if="errors.password" class="au-error">
                    {{ errors.password }}
                </p>
                <PasswordStrength
                    class="mt-2"
                    :password="password"
                    :rules="passwordRules"
                />
            </div>

            <div>
                <label for="password_confirmation" class="sr-only">{{
                    $t('Confirm password')
                }}</label>
                <PasswordInput
                    id="password_confirmation"
                    required
                    autocomplete="new-password"
                    name="password_confirmation"
                    :placeholder="$t('Confirm password')"
                    :passwordrules="passwordRules"
                    :aria-invalid="!!errors.password_confirmation"
                />
                <p v-if="errors.password_confirmation" class="au-error">
                    {{ errors.password_confirmation }}
                </p>
            </div>

            <WorkspaceSlugInput
                class="mt-2"
                :domain="workspaceDomain"
                :error="errors.workspace"
            />

            <div v-if="turnstileSiteKey">
                <TurnstileWidget ref="turnstile" :site-key="turnstileSiteKey" />
                <p v-if="errors.turnstile" class="au-error">
                    {{ errors.turnstile }}
                </p>
            </div>

            <label v-if="!selfHosted" class="au-check mt-1">
                <input type="checkbox" name="marketing_emails" value="1" />
                <span>{{
                    $t(
                        'Send me occasional emails about ServerOS updates, new features, community events and exclusive offers.',
                    )
                }}</span>
            </label>

            <button
                type="submit"
                class="au-btn au-btn-primary mt-1"
                :disabled="processing"
                data-test="register-user-button"
            >
                <LoaderCircle v-if="processing" class="size-4 animate-spin" />
                {{ $t('Create account') }}
            </button>
            <p class="text-center">
                <button
                    type="button"
                    class="au-quiet inline-flex items-center gap-1.5"
                    @click="step = 1"
                >
                    <ArrowLeft class="size-3.5" />
                    {{ $t('Back to name and email') }}
                </button>
            </p>
        </div>
    </Form>

    <template v-if="step === 1 && oauthProviders.length">
        <p class="au-or">{{ $t('or') }}</p>
        <OAuthButtons
            :providers="oauthProviders"
            :google-client-id="googleClientId"
        />
    </template>

    <p class="au-foot">
        {{ $t('Already have an account?') + ' ' }}
        <Link :href="login()" class="au-link">{{ $t('Sign in') }}</Link>
    </p>
</template>
