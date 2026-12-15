<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Form, Head, Link, setLayoutProps } from '@inertiajs/vue3';
import { LoaderCircle } from '@lucide/vue';
import { nextTick, ref, watchEffect } from 'vue';
import { login } from '@/routes';
import { store } from '@/routes/two-factor/login';

// The code step of signing in, worded as serveros.com's own sign-in words it.
const useRecovery = ref(false);
const code = ref('');

watchEffect(() => {
    setLayoutProps(
        useRecovery.value
            ? {
                  title: trans('Use a recovery code'),
                  description: trans(
                      'Enter one of the recovery codes you saved when you turned on two-factor authentication.',
                  ),
              }
            : {
                  title: trans('Enter your code'),
                  description: trans(
                      'Open your authenticator app and enter the 6-digit code for ServerOS.',
                  ),
              },
    );
});

function toggle(clearErrors: () => void): void {
    useRecovery.value = !useRecovery.value;
    code.value = '';
    clearErrors();
    void nextTick(() =>
        document
            .getElementById(useRecovery.value ? 'recovery_code' : 'code')
            ?.focus(),
    );
}

// A pasted or autofilled code is cut down to its six digits.
function onCode(event: Event): void {
    code.value = (event.target as HTMLInputElement).value
        .replace(/\D/g, '')
        .slice(0, 6);
}
</script>

<template>
    <Head :title="$t('Two-factor authentication')" />

    <Form
        v-bind="store.form()"
        reset-on-error
        novalidate
        @error="code = ''"
        #default="{ errors, processing, clearErrors }"
    >
        <div v-if="!useRecovery">
            <label for="code" class="sr-only">{{
                $t('Authentication code')
            }}</label>
            <input
                id="code"
                name="code"
                class="au-field au-code"
                :value="code"
                :placeholder="$t('6-digit code')"
                inputmode="numeric"
                autocomplete="one-time-code"
                pattern="[0-9]*"
                maxlength="6"
                autofocus
                :aria-invalid="!!errors.code"
                aria-describedby="code-error"
                @input="onCode"
            />
            <p v-if="errors.code" id="code-error" class="au-error">
                {{ errors.code }}
            </p>
        </div>
        <div v-else>
            <label for="recovery_code" class="sr-only">{{
                $t('Recovery code')
            }}</label>
            <input
                id="recovery_code"
                name="recovery_code"
                class="au-field font-mono placeholder:font-sans"
                :placeholder="$t('Recovery code')"
                autocomplete="off"
                autocapitalize="off"
                spellcheck="false"
                :aria-invalid="!!errors.recovery_code"
                aria-describedby="recovery-code-error"
            />
            <p
                v-if="errors.recovery_code"
                id="recovery-code-error"
                class="au-error"
            >
                {{ errors.recovery_code }}
            </p>
        </div>

        <button
            type="submit"
            class="au-btn au-btn-primary mt-3"
            :disabled="processing"
        >
            <LoaderCircle v-if="processing" class="size-4 animate-spin" />
            {{ $t('Verify') }}
        </button>

        <p class="au-foot">
            <button
                type="button"
                class="au-link"
                @click="() => toggle(clearErrors)"
            >
                {{
                    useRecovery
                        ? $t('Use your authenticator app instead')
                        : $t('Use a recovery code instead')
                }}
            </button>
        </p>
    </Form>

    <p class="mt-3 text-center">
        <Link :href="login()" class="au-quiet">{{
            $t('Back to sign in')
        }}</Link>
    </p>
</template>
