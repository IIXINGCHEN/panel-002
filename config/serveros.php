<?php

return [
    'status_page' => env('SERVEROS_STATUS_PAGE'),

    'egress_ip' => env('SERVEROS_EGRESS_IP'),

    // The panel and the daemon are both public under the AGPL-3.0.
    'open_source' => (bool) env('SERVEROS_OPEN_SOURCE', true),

    'edition' => env('SERVEROS_EDITION', 'self-hosted'),

    // Where workspaces live: https://<this>/<workspace-slug>/... Empty means
    // cloud.<APP_DOMAIN> on ServerOS Cloud and APP_DOMAIN itself when self-hosted.
    'dashboard_domain' => env('DASHBOARD_DOMAIN'),

    'sign_ups' => env('SERVEROS_SIGN_UPS', 'closed'),

    // The Agents page (coding agents on your own machines). A preview: off
    // unless SERVEROS_AGENTS is set.
    'agents' => (bool) env('SERVEROS_AGENTS', false),

    // Moving a machine's apps onto another machine. Off unless SERVEROS_MOVES
    // is set; the machine file and the move check work either way, and a
    // move already under way can always be finished, rolled back or cancelled.
    // true, false, or "staff": only the panel's admins, to try moves on real machines first.
    'moves' => env('SERVEROS_MOVES', false),

    // The new dashboard's phone layout (tab bar, phone header, pull to refresh, the offline
    // bar). The ServerOS app always has it. In a phone's browser it's off unless SERVEROS_MOBILE
    // is set: true, false, or "staff" for the panel's admins only.
    'mobile' => env('SERVEROS_MOBILE', false),

    // Self-hosted behind a Cloudflare Tunnel (SERVEROS_TUNNEL=cloudflare):
    // cloudflared hands the panel plain HTTP from inside the server, so the
    // visitor's address comes from Cloudflare's headers.
    'tunnel' => env('SERVEROS_TUNNEL'),

    // caddy once the server's own Caddy has ports 80 and 443 and hands the
    // panel its visitors (serveros-panel share-ports), so their address
    // comes from its headers.
    'front' => env('SERVEROS_FRONT'),

    // cloudflared's ready check, on its metrics port next to the panel.
    'tunnel_ready_url' => env('SERVEROS_TUNNEL_READY_URL', 'http://cloudflared:20241/ready'),

    'brand' => [
        'company' => env('SERVEROS_COMPANY'),
        'address' => env('SERVEROS_COMPANY_ADDRESS'),
        'website' => env('SERVEROS_WEBSITE_NAME'),
        'terms_url' => env('SERVEROS_TERMS_URL'),
        'privacy_url' => env('SERVEROS_PRIVACY_URL'),
        'source_url' => env('SERVEROS_SOURCE_URL', 'https://github.com/serveroshq/panel'),
        'discord_url' => env('SERVEROS_DISCORD_URL', 'https://discord.gg/serveros'),
        'roadmap_url' => env('SERVEROS_ROADMAP_URL', 'https://serveros.com/roadmap'),
        'agent_email' => env('SERVEROS_AGENT_EMAIL'),
    ],

    'install' => [
        'docker' => (bool) env('SERVEROS_DOCKER', false),
        'path' => env('SERVEROS_INSTALL_PATH'),
    ],

    'updates' => [
        'version_file' => base_path('VERSION'),
        'feed_url' => env('SERVEROS_UPDATE_FEED_URL', 'https://api.github.com/repos/serveroshq/panel/releases?per_page=100'),
    ],

    // The card on a self-hosted install's home page asking its admins to
    // donate or get a ServerOS license. SERVEROS_SUPPORT_ASK=false hides it.
    'support_ask' => [
        'enabled' => (bool) env('SERVEROS_SUPPORT_ASK', true),
        'donate_url' => env('SERVEROS_DONATE_URL', 'https://serveros.com/donate'),
    ],

    // Where a self-hosted install's admins buy a ServerOS license, and what it
    // costs a year by the machines it covers (prices in pence). Every place
    // the panel offers a license reads these.
    'license' => [
        'url' => env('SERVEROS_LICENSE_URL', 'https://serveros.com/settings/licenses'),
        'currency' => env('SERVEROS_LICENSE_CURRENCY', 'GBP'),
        'prices' => [
            ['machines' => 10, 'price' => (int) env('SERVEROS_LICENSE_PRICE_10', 19_900)],
            ['machines' => 50, 'price' => (int) env('SERVEROS_LICENSE_PRICE_50', 99_900)],
            ['machines' => 250, 'price' => (int) env('SERVEROS_LICENSE_PRICE_250', 399_900)],
        ],
    ],

    'telemetry' => [
        'enabled' => (bool) env('SERVEROS_TELEMETRY', true),
        'url' => env('SERVEROS_TELEMETRY_URL', 'https://serveros.com/api/installs/ping'),
    ],

    'self_hosted' => [
        'machines' => env('SERVEROS_SELF_HOSTED_MACHINES'),
        'mcp_calls' => env('SERVEROS_SELF_HOSTED_MCP_CALLS'),
        'log_retention_days' => env('SERVEROS_SELF_HOSTED_LOG_RETENTION_DAYS', 30),
        'log_lines_per_day' => env('SERVEROS_SELF_HOSTED_LOG_LINES_PER_DAY', 5_000_000),
        'activity_retention_days' => env('SERVEROS_SELF_HOSTED_ACTIVITY_RETENTION_DAYS', 365),
        'monitors' => env('SERVEROS_SELF_HOSTED_MONITORS', 1_000),
        'min_monitor_interval' => env('SERVEROS_SELF_HOSTED_MIN_MONITOR_INTERVAL', 30),
        'status_subscribers' => env('SERVEROS_SELF_HOSTED_STATUS_SUBSCRIBERS', 100_000),
        'api_requests_per_minute' => env('SERVEROS_SELF_HOSTED_API_REQUESTS_PER_MINUTE', 1_000),
        'app_copies' => env('SERVEROS_SELF_HOSTED_APP_COPIES'),
    ],

    'workflow_outside_emails_per_day' => (int) env('SERVEROS_WORKFLOW_OUTSIDE_EMAILS_PER_DAY', 200),

    'legacy_admin_emails' => (string) env('SERVEROS_ADMIN_EMAILS', ''),

    // How long a log search reads before it stops and offers to go on.
    'log_search_budget_ms' => (int) env('SERVEROS_LOG_SEARCH_BUDGET_MS', 2500),
];
