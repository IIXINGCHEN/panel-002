<script setup lang="ts">
type Props = {
    title: string;
    description?: string;
    toolbar?: boolean;
    /** The header already names the page: keep the heading for screen readers only. */
    quiet?: boolean;
    /** Show the description and actions below the screen-reader heading when quiet. */
    quietIntro?: boolean;
};

defineProps<Props>();
</script>

<template>
    <div
        data-theme-part="page"
        class="workspace-panel @container flex min-h-full w-full flex-col px-4 pt-8 pb-12 font-ui text-(--ds-text) sm:px-8"
        :class="[toolbar ? 'gap-4' : 'gap-6', quiet ? 'pt-5!' : '']"
    >
        <header data-theme-part="page-header" class="flex flex-col gap-5">
            <h1 v-if="quiet" class="sr-only">{{ title }}</h1>
            <div
                v-if="!quiet || quietIntro"
                class="flex flex-wrap justify-between gap-x-6 gap-y-4"
                :class="quiet && quietIntro ? 'items-start' : 'items-end'"
            >
                <div class="flex min-w-0 flex-1 basis-80 flex-col gap-1">
                    <slot v-if="!quiet" name="title">
                        <h1
                            data-theme-part="page-title"
                            class="text-[21px]/7 font-semibold tracking-[-0.01em]"
                        >
                            {{ title }}
                        </h1>
                    </slot>
                    <p
                        v-if="description || $slots.description"
                        :class="
                            quiet && quietIntro
                                ? 'text-[13.5px]/[21px] text-pretty text-fg-tertiary'
                                : 'text-[14px]/5 text-(--ds-text-muted)'
                        "
                    >
                        <slot name="description">{{ description }}</slot>
                    </p>
                </div>
                <div
                    v-if="$slots.actions && !$slots.tabs"
                    class="ds-page-actions flex flex-wrap items-center gap-2 max-sm:w-full"
                >
                    <slot name="actions" />
                </div>
            </div>

            <div
                v-if="$slots.tabs"
                class="flex flex-wrap items-center gap-2 @min-[1190px]:flex-nowrap"
            >
                <div
                    class="max-w-full min-w-0 max-sm:w-full @min-[1190px]:shrink-0"
                >
                    <slot name="tabs" />
                </div>
                <div
                    v-if="$slots.actions"
                    class="ds-page-actions ml-auto flex grow flex-wrap items-center justify-end gap-2 @min-[1190px]:min-w-0 @min-[1190px]:flex-nowrap @min-[1190px]:[&>*:not(label)]:shrink-0 [&>label]:grow @min-[1190px]:[&>label]:grow-0"
                >
                    <slot name="actions" />
                </div>
            </div>
        </header>

        <slot />
    </div>
</template>
