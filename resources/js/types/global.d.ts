import type { Directive } from 'vue';
import type { Auth } from '@/types/auth';
import type { WorkspaceAccess, WorkspaceSummary } from '@/types/workspace';

declare module 'vite/client' {
    interface ImportMetaEnv {
        readonly VITE_APP_NAME: string;
        [key: string]: string | boolean | undefined;
    }

    interface ImportMeta {
        readonly env: ImportMetaEnv;
        readonly glob: <T>(pattern: string) => Record<string, () => Promise<T>>;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            appUrl: string;
            /** True on a self-hosted panel, false on serveros.com. */
            selfHostedEdition: boolean;
            dashboardUrl: string;
            /** The list of all your workspaces. In the ServerOS app it stays on this panel. */
            workspacesUrl: string;
            statusUrl: string | null;
            brand: {
                company: string | null;
                terms: string | null;
                privacy: string | null;
                source: string | null;
                roadmap: string | null;
            };
            docsUrl: string;
            feedbackUrl: string | null;
            promo: { code: string; offer: string } | null;
            cloudCredit?: string | null;
            workspaceNotice?: {
                text: string;
                action: string;
                href: string;
                image?: string | null;
                /** Defaults to 'brand'. */
                tone?: 'calm' | 'brand';
                /** Open the link in a new tab. */
                newTab?: boolean;
                /** Our robot looks out of the banner, on the new dashboard. */
                robot?: boolean;
                /** A second, quieter link, opened in a new tab. */
                more?: { label: string; href: string } | null;
                /** Hideable for `days`, remembered in this browser under `key`. */
                dismiss?: { key: string; days: number } | null;
            } | null;
            upgrade?: { href: string; label: string } | null;
            auth: Auth;
            workspaces: WorkspaceSummary[];
            /** Your own account settings, on pages outside a workspace. */
            accountSettingsUrl?: string | null;
            workspaceAccess: WorkspaceAccess | null;
            workspaceBase?: string | null;
            sidebarOpen: boolean;
            /** Open in the ServerOS app on a phone, not in a browser. */
            nativeApp?: boolean;
            /** The new dashboard's phone layout: in the app, and where SERVEROS_MOBILE is on. */
            mobileLayout?: boolean;
            [key: string]: unknown;
        };
    }
}

declare module 'vue' {
    interface GlobalDirectives {
        vFocus: Directive<HTMLElement, boolean | undefined>;
    }

    interface ComponentCustomProperties {
        $inertia: typeof Router;
        $page: Page;
        $headManager: ReturnType<typeof createHeadManager>;
    }
}
