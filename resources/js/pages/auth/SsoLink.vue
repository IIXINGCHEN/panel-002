<script setup lang="ts">
import { LoaderCircle } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { Form, Head, setLayoutProps, Link } from '@inertiajs/vue3';
import { usePasskeyVerify } from '@laravel/passkeys/vue';
import { ref } from 'vue';
import { SolarKeyRound as KeyRound } from '@/lib/solarIcons';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import { Input } from '@/components/ui/input';
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';

const props = defineProps<{
    email: string;
    workspace: string;
    connection: string;
    stage: 'password' | 'code';
}>();

setLayoutProps({
    title: trans('Link your ServerOS account'),
    description: trans(
        ':email already has a ServerOS account. Sign in to it once to link it to :connection at :workspace. After that, SSO signs you straight in.',
        {
            email: props.email,
            connection: props.connection,
            workspace: props.workspace,
        },
    ),
});

const code = ref('');
const recovery = ref(false);

// A full page load, not an Inertia visit: the workspace may be on another domain.
const {
    verify,
    isLoading: passkeyLoading,
    error: passkeyError,
    isSupported: passkeySupported,
} = usePasskeyVerify({
    routes: {
        options: '/sso/link/passkey/options',
        submit: '/sso/link/passkey',
    },
    onSuccess: (response) => {
        window.location.assign(response.redirect ?? '/login');
    },
});
</script>

<template>
    <Head :title="$t('Link your ServerOS account')" />

    <div class="flex flex-col gap-6">
        <template v-if="stage === 'password'">
            <div v-if="passkeySupported" class="grid gap-2">
                <button
                    type="button"
                    class="au-btn au-btn-secondary"
                    :disabled="passkeyLoading"
                    @click="verify"
                >
                    <Spinner v-if="passkeyLoading" />
                    <KeyRound v-else class="h-4 w-4" />
                    {{ $t('Use a passkey') }}
                </button>
                <InputError
                    v-if="passkeyError"
                    class="text-center"
                    :message="passkeyError"
                />
                <p class="au-or mb-1!">{{ $t('or') }}</p>
            </div>

            <Form
                action="/sso/link"
                method="post"
                reset-on-error
                v-slot="{ errors, processing }"
            >
                <div class="grid gap-4">
                    <div class="grid gap-2">
                        <Label for="password">{{ $t('Password') }}</Label>
                        <PasswordInput
                            id="password"
                            name="password"
                            required
                            autocomplete="current-password"
                            autofocus
                        />
                        <InputError :message="errors.password" />
                    </div>
                    <button
                        class="au-btn au-btn-primary"
                        :disabled="processing"
                    >
                        <LoaderCircle
                            v-if="processing"
                            class="size-4 animate-spin"
                        />
                        {{ $t('Link account') }}
                    </button>
                </div>
            </Form>

            <p class="text-center text-[14px]/5 text-(--ds-text-muted)">
                {{ $t('No password yet?') + ' ' }}
                <Link href="/forgot-password" class="au-link">{{
                    $t('Set one by email')
                }}</Link>
            </p>
        </template>

        <Form
            v-else
            action="/sso/link/code"
            method="post"
            reset-on-error
            class="grid gap-4"
            @error="code = ''"
            v-slot="{ errors, processing }"
        >
            <template v-if="!recovery">
                <p class="text-center text-[14px]/5 text-(--ds-text)">
                    {{ $t('Enter the code from your authenticator app.') }}
                </p>
                <input type="hidden" name="code" :value="code" />
                <div class="flex justify-center">
                    <InputOTP
                        id="otp"
                        v-model="code"
                        :maxlength="6"
                        :disabled="processing"
                        autofocus
                    >
                        <InputOTPGroup>
                            <InputOTPSlot
                                v-for="index in 6"
                                :key="index"
                                :index="index - 1"
                            />
                        </InputOTPGroup>
                    </InputOTP>
                </div>
                <InputError class="text-center" :message="errors.code" />
            </template>
            <template v-else>
                <Input
                    name="recovery_code"
                    type="text"
                    :placeholder="$t('Enter recovery code')"
                    required
                />
                <InputError :message="errors.recovery_code" />
            </template>
            <button
                class="au-btn au-btn-primary"
                type="submit"
                :disabled="processing"
            >
                <LoaderCircle v-if="processing" class="size-4 animate-spin" />
                {{ $t('Link account') }}
            </button>
            <button
                type="button"
                class="cursor-pointer text-center text-[14px]/5 text-(--ds-text-muted) underline underline-offset-4"
                @click="recovery = !recovery"
            >
                {{
                    recovery
                        ? $t('Use a code from your app instead')
                        : $t('Use a recovery code instead')
                }}
            </button>
        </Form>

        <p class="text-center text-[14px]/5 text-(--ds-text-muted)">
            {{ $t('Not your account?') + ' ' }}
            <Link href="/login" class="au-link">{{
                $t('Sign in another way')
            }}</Link>
        </p>
    </div>
</template>
