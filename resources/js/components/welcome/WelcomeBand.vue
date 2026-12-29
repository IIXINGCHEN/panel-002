<template>
    <!-- The band beside sign-in and the welcome steps, as serveros.com draws it: our blues, dark to light,
         with a real screen of the dashboard in the slot. Hidden below 1024px. -->
    <div
        class="band sticky top-0 h-svh w-1/2 max-w-[880px] shrink-0 overflow-hidden border-l border-white/[0.09]"
        aria-hidden="true"
    >
        <slot />
    </div>
</template>

<style scoped>
.band {
    background: linear-gradient(
        #0d1240,
        #141d66 18%,
        #2230a0 38%,
        #3344c4 58%,
        #6f80f5 76%,
        #a3b0e5 90%,
        #c3ccff
    );
}
</style>
