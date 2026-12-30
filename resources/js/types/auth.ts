export type User = {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    email_verified_at: string | null;
    two_factor_enabled?: boolean;
    mcp_terms_accepted_at?: string | null;
    nav_layout?: 'top' | 'sidebar' | null;
    dashboard_design?: 'new' | 'classic' | null;
    /** Set when they were moved off the original dashboard, which they can still go back to. */
    moved_to_new_dashboard_at?: string | null;
    blur_ips?: boolean;
    appearance?: 'light' | 'dark' | 'system' | null;
    appearance_version?: number;
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
};

export type Auth = {
    user: User;
};

export type Passkey = {
    id: number;
    name: string;
    authenticator: string | null;
    created_at_diff: string;
    last_used_at_diff: string | null;
};

export type TwoFactorConfigContent = {
    title: string;
    description: string;
    buttonText: string;
};
