<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import type { TokenGuide as Guide } from '@/components/integrations/integrations';
import {
    copyPrompt as copyPromptTo,
    openLinkOf,
    variantFor,
} from '@/components/integrations/tokenGuide';
import { toast } from '@/lib/toast';

const {
    guide,
    link = null,
    linkLabel = null,
} = defineProps<{
    guide: Guide;
    link?: string | null;
    linkLabel?: string | null;
}>();

const extras = ref<string[]>([]);
// Set when the browser won't copy, so the prompt is shown to select.
const showPrompt = ref(false);

// The variants are built on the server, one per mix of extras, so the link,
// the prompt and the list always agree.
const variant = computed(() => variantFor(guide, extras.value));

async function copyPrompt(): Promise<void> {
    if (!variant.value) return;

    if (
        await copyPromptTo(variant.value, (text) =>
            navigator.clipboard.writeText(text),
        )
    ) {
        toast.success(trans('Copied the prompt. Paste it into your agent.'));

        return;
    }

    showPrompt.value = true;
    toast.error(trans('Couldn’t copy. Select it and copy it yourself.'));
}
</script>

<template>
    <div
        v-if="variant"
        class="flex flex-col gap-2.5 rounded-[10px] border-[0.5px] border-edge-card bg-surface-card px-3.5 py-3"
    >
        <div class="flex flex-wrap items-center gap-2">
            <DashButton
                :href="openLinkOf(variant)"
                external
                icon="open-fill"
                :label="$t('Create token in Cloudflare')"
            />
            <DashButton
                icon="copy"
                :label="$t('Copy prompt')"
                @click="copyPrompt"
            />
        </div>
        <pre
            v-if="showPrompt"
            class="max-h-[200px] overflow-auto rounded-[8px] border-[0.5px] border-edge-field bg-surface-field px-3 py-2.5 font-ui-mono text-[11.5px]/[17px] break-words whitespace-pre-wrap text-fg-secondary select-all"
            >{{ variant.prompt }}</pre>
        <p class="text-[12px]/4 text-fg-muted">
            {{ variant.hint }}
        </p>

        <fieldset class="flex flex-wrap items-center gap-x-4 gap-y-1">
            <legend class="sr-only">{{ $t('Extra permissions') }}</legend>
            <span class="text-[12px]/4 text-fg-tertiary">{{
                $t('Also add')
            }}</span>
            <label
                v-for="extra in guide.extras"
                :key="extra.key"
                class="flex cursor-pointer items-center gap-1.5 text-[12.5px]/5 text-fg-secondary"
            >
                <input
                    v-model="extras"
                    type="checkbox"
                    :value="extra.key"
                    class="accent-(--ds-blue)"
                />
                {{ extra.label }}
            </label>
        </fieldset>

        <div aria-live="polite">
            <p v-if="variant.byHand.length" class="text-[12px]/4 text-fg-muted">
                {{
                    $t(
                        'The link can’t fill in :permissions. Add them by hand in Cloudflare.',
                        { permissions: variant.byHand.join(', ') },
                    )
                }}
            </p>
        </div>

        <details class="group">
            <summary
                class="flex cursor-pointer list-none items-center gap-1.5 text-[12px]/4 text-fg-tertiary hover:text-fg-primary [&::-webkit-details-marker]:hidden"
            >
                <FilledIcon
                    name="chevron-right"
                    :size="12"
                    class="transition-transform group-open:rotate-90"
                />
                {{ $t('Add the permissions by hand') }}
            </summary>
            <div class="flex flex-col gap-2 pt-2 pl-[18px]">
                <p class="text-[12px]/4 text-fg-muted">
                    {{
                        variant.account
                            ? $t(
                                  'Create a custom token with these permissions, for the zones ServerOS may change and the account they are in.',
                              )
                            : $t(
                                  'Create a custom token with these permissions, for the zones ServerOS may change.',
                              )
                    }}
                </p>
                <ul
                    class="flex flex-col gap-0.5 font-ui-mono text-[11.5px]/[17px] text-fg-secondary"
                >
                    <li
                        v-for="permission in variant.permissions"
                        :key="permission"
                    >
                        {{ permission }}
                    </li>
                </ul>
                <a
                    v-if="link"
                    :href="link"
                    target="_blank"
                    rel="noopener"
                    class="inline-flex w-fit items-center gap-1 text-[12px]/4 text-fg-muted hover:text-fg-primary"
                    >{{ linkLabel ?? link
                    }}<FilledIcon name="open-fill" :size="12"
                /></a>
            </div>
        </details>
    </div>
</template>
