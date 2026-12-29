<script setup lang="ts">
import type { DialogContentEmits, DialogContentProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import { X } from "@lucide/vue"
import { reactiveOmit } from "@vueuse/core"
import {
  DialogClose,
  DialogContent,
  DialogPortal,
  injectDialogRootContext,
  useForwardPropsEmits,
} from "reka-ui"
import { cn } from "@/lib/utils"
import { haptic } from "@/native/bridge"
import DialogOverlay from "./DialogOverlay.vue"

defineOptions({
  inheritAttrs: false,
})

const props = withDefaults(defineProps<DialogContentProps & { class?: HTMLAttributes["class"], showCloseButton?: boolean }>(), {
  showCloseButton: true,
})
const emits = defineEmits<DialogContentEmits>()

const delegatedProps = reactiveOmit(props, "class")

const forwarded = useForwardPropsEmits(delegatedProps, emits)

// In the phone layout (html.mobile-ui, under 768px) every dialog is a bottom sheet (app.css), with
// a handle at the top to drag it closed the way a phone's own sheets close. Elsewhere the handle
// isn't drawn and none of this runs.
const dialog = injectDialogRootContext(null)

let sheet: HTMLElement | null = null
let startY = 0
let startedAt = 0
let dragged = 0

function grab(event: TouchEvent): void {
  sheet = (event.currentTarget as HTMLElement).closest<HTMLElement>("[data-slot='dialog-content']")
  if (!sheet) return

  startY = event.touches[0].clientY
  startedAt = performance.now()
  dragged = 0
  sheet.style.transition = "none"
}

function drag(event: TouchEvent): void {
  if (!sheet) return

  dragged = Math.max(0, event.touches[0].clientY - startY)
  sheet.style.transform = `translateY(${dragged}px)`
}

function release(): void {
  const el = sheet
  sheet = null
  if (!el) return

  // Far enough, or a quick flick down: it goes. Otherwise it springs back.
  const speed = dragged / Math.max(1, performance.now() - startedAt)
  if (dialog && (dragged > 120 || (dragged > 40 && speed > 0.5))) {
    haptic("light")
    el.style.transition = "transform 200ms cubic-bezier(0.4, 0, 1, 1)"
    el.style.transform = "translateY(100%)"
    window.setTimeout(() => {
      // It's already off screen, so the usual closing animation would only jump it back.
      el.style.animation = "none"
      dialog.onOpenChange(false)
      window.setTimeout(() => {
        el.style.removeProperty("animation")
        el.style.removeProperty("transform")
        el.style.removeProperty("transition")
      }, 400)
    }, 190)

    return
  }

  el.style.transition = "transform 280ms cubic-bezier(0.32, 0.72, 0, 1)"
  el.style.transform = ""
}
</script>

<template>
  <DialogPortal>
    <DialogOverlay />
    <DialogContent
      data-slot="dialog-content"
      v-bind="{ ...$attrs, ...forwarded }"
      :class="
        cn(
          'bg-background data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0 data-[state=closed]:zoom-out-95 data-[state=open]:zoom-in-95 fixed top-[50%] left-[50%] z-50 grid grid-cols-1 w-full max-w-[calc(100%-2rem)] max-h-[calc(100dvh-2rem)] overflow-y-auto translate-x-[-50%] translate-y-[-50%] gap-4 rounded-lg border p-6 shadow-lg duration-200 sm:max-w-lg',
          props.class,
        )"
    >
      <div
        data-slot="dialog-grab"
        aria-hidden="true"
        @touchstart.passive="grab"
        @touchmove.passive="drag"
        @touchend="release"
        @touchcancel="release"
      >
        <span />
      </div>

      <slot />

      <DialogClose
        v-if="showCloseButton"
        data-slot="dialog-close"
        class="absolute top-4 right-4 cursor-pointer rounded-md opacity-70 transition-opacity outline-none hover:opacity-100 focus-visible:opacity-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring) disabled:pointer-events-none [&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*='size-'])]:size-4"
      >
        <X class="mi-close" />
        <span class="sr-only">Close</span>
      </DialogClose>
    </DialogContent>
  </DialogPortal>
</template>
