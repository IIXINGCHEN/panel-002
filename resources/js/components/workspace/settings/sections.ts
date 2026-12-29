import type { ComputedRef, InjectionKey } from 'vue';

export const SETTINGS_SECTIONS: InjectionKey<boolean> =
    Symbol('settings-sections');

/** The title of the settings page a section is on. */
export const SETTINGS_PAGE: InjectionKey<ComputedRef<string | null>> =
    Symbol('settings-page');
