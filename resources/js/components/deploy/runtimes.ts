import { trans } from 'laravel-vue-i18n';
import type { FieldOption } from '@/components/machines/settings/FieldSelect.vue';

/** A language an app is built on, and the versions of it to pick from. */
export type Runtime = {
    key: string;
    label: string;
    /** The one it's on now, or empty when Railpack works it out. */
    version: string;
    versions: { value: string; ended: boolean }[];
    /** Railpack's name for it. */
    language?: string;
};

export function runtimeOptions(runtime: Runtime): FieldOption<string>[] {
    return [
        ...(runtime.version === ''
            ? [
                  {
                      value: '',
                      label: trans('Automatic'),
                      hint: trans('Read from your repository'),
                  },
              ]
            : []),
        ...runtime.versions.map((version) => ({
            value: version.value,
            label: `${runtime.label} ${version.value}`,
            hint: version.ended ? trans('No more security updates') : undefined,
        })),
    ];
}
