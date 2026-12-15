<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted } from 'vue';
import WelcomeBand from '@/components/welcome/WelcomeBand.vue';
import { getStoredAppearance, updateTheme } from '@/composables/useAppearance';
import { home } from '@/routes';

// Every sign-in page (sign in, sign up, two-factor, confirm password, reset, verify, invites, SSO), laid out
// as serveros.com's own sign-in pages are (the site's ColourAuth): the form on the navy, with the title at
// the top of its column, and on wide screens the pixel band with the real dashboard set into it. Below
// 1024px the band goes and the form has the page to itself. It's the same on cloud and self-hosted.
//
// terms: the "By continuing you agree" line, for the pages that sign someone in or up. Steps taken once
// signed in (confirm password, two-factor, verify email) leave it out.
defineProps<{
    title?: string;
    description?: string;
    terms?: boolean;
}>();

const brand = usePage().props.brand;

// Drawn on the navy, whatever the dashboard's theme; the theme comes back on the way out.
onMounted(() => updateTheme('dark'));
onBeforeUnmount(() => updateTheme(getStoredAppearance() || 'system'));
</script>

<template>
    <div class="au flex min-h-svh font-ui antialiased">
        <div
            class="flex min-w-0 flex-1 flex-col px-5 pt-6 pb-8 sm:px-8 sm:pt-7"
        >
            <header class="flex items-center justify-between gap-4">
                <Link
                    :href="home()"
                    :aria-label="$t('Back to ServerOS')"
                    class="inline-flex items-center gap-[9px] text-(--au-ink) focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-(--au-muted)"
                >
                    <img
                        src="/images/landing/serveros-logo.svg"
                        alt=""
                        class="size-[20px] object-contain"
                    />
                    <span
                        class="text-[19px]/[22px] font-semibold tracking-[-0.03em]"
                        >ServerOS</span
                    >
                </Link>
            </header>

            <main
                id="main"
                class="flex flex-1 flex-col items-center justify-center py-14"
            >
                <div class="w-full max-w-[360px]">
                    <template v-if="title">
                        <h1 class="au-title">{{ title }}</h1>
                        <p v-if="description" class="au-lede">
                            {{ description }}
                        </p>
                    </template>

                    <div :class="title ? 'mt-8' : ''">
                        <slot />
                    </div>

                    <p
                        v-if="terms && (brand.terms || brand.privacy)"
                        class="mt-10 text-center text-[12px]/[18px] text-balance text-(--au-muted)"
                    >
                        {{ $t('By continuing you agree to our') + ' ' }}
                        <template v-if="brand.terms">
                            <a :href="brand.terms" class="au-link">{{
                                $t('terms')
                            }}</a>
                        </template>
                        <template v-if="brand.terms && brand.privacy">
                            {{ ' ' + $t('and') + ' ' }}
                        </template>
                        <template v-if="brand.privacy">
                            <a :href="brand.privacy" class="au-link">{{
                                $t('privacy policy')
                            }}</a> </template
                        >.
                    </p>
                </div>
            </main>
        </div>

        <WelcomeBand class="hidden lg:block">
            <div
                class="absolute top-[24%] left-[10%] w-[1200px] overflow-hidden border border-r-0 border-white/[0.16] bg-[#181818] shadow-[0_1px_2px_rgb(20_19_30/0.5),0_32px_80px_-24px_rgb(20_19_30/0.85)]"
            >
                <img
                    src="/images/welcome/dashboard.webp"
                    alt=""
                    width="1920"
                    height="1200"
                    loading="lazy"
                    decoding="async"
                    class="block h-auto w-full select-none"
                />
            </div>
        </WelcomeBand>
    </div>
</template>
