<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Form, Head } from '@inertiajs/vue3';
import { LoaderCircle } from '@lucide/vue';
import { ref } from 'vue';
import PasswordInput from '@/components/PasswordInput.vue';
import PasswordStrength from '@/components/PasswordStrength.vue';
import { update } from '@/routes/password';

defineOptions({
    layout: {
        title: trans('Choose a new password'),
        description: trans('Once it’s saved, you’ll sign in with it.'),
    },
});

const props = defineProps<{
    token: string;
    email: string;
    passwordRules: string;
}>();

const inputEmail = ref(props.email);

const password = ref('');
function onPassword(event: Event): void {
    password.value = (event.target as HTMLInputElement).value;
}
</script>

<template>
    <Head :title="$t('Choose a new password')" />

    <Form
        v-bind="update.form()"
        :transform="(data) => ({ ...data, token, email })"
        :reset-on-success="['password', 'password_confirmation']"
        novalidate
        v-slot="{ errors, processing }"
        class="flex flex-col gap-3"
    >
        <div>
            <label for="email" class="sr-only">{{ $t('Email address') }}</label>
            <input
                id="email"
                type="email"
                name="email"
                class="au-field"
                autocomplete="email"
                v-model="inputEmail"
                readonly
                :aria-invalid="!!errors.email"
            />
            <p v-if="errors.email" class="au-error">{{ errors.email }}</p>
        </div>

        <div>
            <label for="password" class="sr-only">{{ $t('Password') }}</label>
            <PasswordInput
                id="password"
                name="password"
                @input="onPassword"
                autocomplete="new-password"
                autofocus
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
                name="password_confirmation"
                autocomplete="new-password"
                :placeholder="$t('Confirm password')"
                :passwordrules="passwordRules"
                :aria-invalid="!!errors.password_confirmation"
            />
            <p v-if="errors.password_confirmation" class="au-error">
                {{ errors.password_confirmation }}
            </p>
        </div>

        <button
            type="submit"
            class="au-btn au-btn-primary mt-1"
            :disabled="processing"
            data-test="reset-password-button"
        >
            <LoaderCircle v-if="processing" class="size-4 animate-spin" />
            {{ $t('Save password') }}
        </button>
    </Form>
</template>
