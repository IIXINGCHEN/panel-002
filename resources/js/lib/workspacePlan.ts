import { trans } from 'laravel-vue-i18n';
import type { WorkspaceBilling } from '@/types';

export type PlanBadgeTone = 'neutral' | 'trial' | 'none';

/**
 * The badge beside a workspace: only what someone needs to act on. Features don't depend on what
 * a workspace pays, so it never names a plan.
 */
export function planBadge(billing: WorkspaceBilling): {
    label: string;
    tone: PlanBadgeTone;
} | null {
    if (billing.selfHosted) {
        return { label: trans('SELF-HOSTED'), tone: 'neutral' };
    }

    if (billing.onTrial) {
        return { label: trans('TRIAL'), tone: 'trial' };
    }

    if (!billing.active) {
        return { label: trans('NEEDS BILLING'), tone: 'none' };
    }

    return null;
}

export const planBadgeTones: Record<PlanBadgeTone, string> = {
    neutral:
        'border-(--ds-border-strong) bg-(--ds-field) text-(--ds-text-secondary)',
    trial: 'border-(--ds-blue-border) bg-(--ds-blue-bg)/70 text-(--ds-blue-strong)',
    none: 'border-(--ds-amber-border) bg-(--ds-amber-bg)/60 text-(--ds-amber)',
};

export function planSummary(billing: WorkspaceBilling): {
    label: string;
    tone: PlanBadgeTone;
} {
    if (billing.selfHosted) {
        return { label: trans('Self-hosted'), tone: 'neutral' };
    }

    if (billing.onTrial) {
        const days = billing.trialDaysLeft ?? 0;

        return {
            label: trans(
                days === 1
                    ? 'Trial · :count day left'
                    : 'Trial · :count days left',
                { count: String(days) },
            ),
            tone: 'trial',
        };
    }

    if (!billing.active) {
        return { label: trans('Billing needs attention'), tone: 'none' };
    }

    return {
        label: trans(
            billing.machineCount === 1 ? ':count machine' : ':count machines',
            { count: String(billing.machineCount) },
        ),
        tone: 'neutral',
    };
}
