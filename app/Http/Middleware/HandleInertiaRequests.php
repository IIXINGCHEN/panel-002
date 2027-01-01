<?php

namespace App\Http\Middleware;

use App\Http\Controllers\GitHubAppSetupController;
use App\Mcp\Install\PanelReleases;
use App\Models\AgentTask;
use App\Models\Workspace;
use App\Support\Admin\Impersonation;
use App\Support\Brand;
use App\Support\ClassicDashboard;
use App\Support\Docs\DocsUrl;
use App\Support\Edition;
use App\Support\Extensions\Extensions;
use App\Support\Extensions\MarketingSite;
use App\Support\GitHub\GitHubApp;
use App\Support\InstallPing;
use App\Support\Mobile\MobileLayout;
use App\Support\Mobile\NativeApp;
use App\Support\SetupGuide;
use App\Support\Theme\DashboardTheme;
use App\Support\Updates\PanelUpdates;
use App\Support\Workspaces\Dashboard;
use App\Support\Workspaces\DashboardRail;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route as Router;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /** @var string */
    protected $rootView = 'app';

    public function shouldServerRender(Request $request): bool
    {
        return $this->isMarketing($request) && app()->getLocale() === 'en';
    }

    public function rootView(Request $request): string
    {
        $site = $this->marketingSite($request);

        return $site === null ? $this->rootView : $site->rootView;
    }

    protected function isMarketing(Request $request): bool
    {
        return $this->marketingSite($request) !== null;
    }

    private function marketingSite(Request $request): ?MarketingSite
    {
        $site = app(Extensions::class)->marketingSite();

        return $site !== null && $site->routes !== [] && $request->routeIs(...$site->routes) ? $site : null;
    }

    public function version(Request $request): ?string
    {
        $version = ClassicDashboard::chosenBy($request->user())
            ? ClassicDashboard::version()
            : parent::version($request);

        return $this->isMarketing($request) ? 'marketing-'.$version : $version;
    }

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        $setup = null;
        $setupGuide = function () use ($request, &$setup): ?array {
            $workspace = $request->route('workspace');

            if (! $request->routeIs('workspace.*') || ! $workspace instanceof Workspace || $request->user() === null) {
                return null;
            }

            return $setup ??= SetupGuide::sidebar($workspace, $request->user());
        };

        $mine = null;
        $workspaces = function () use ($request, &$mine): array {
            return $mine ??= $request->user()?->workspaces()
                ->orderBy('name')
                ->get()
                ->map(fn (Workspace $workspace) => [
                    'id' => $workspace->id,
                    'name' => $workspace->name,
                    'slug' => $workspace->slug,
                    'host' => $workspace->host(),
                    'url' => $workspace->url(),
                    'switchUrl' => route('workspace.switch', ['workspace' => $workspace->slug]),
                    'logoUrl' => $workspace->logoUrl(),
                    'pinnedAt' => $workspace->pivot->pinned_at === null ? null : (string) $workspace->pivot->pinned_at,
                ])
                ->all() ?? [];
        };

        $shared = [
            ...parent::share($request),
            'name' => config('app.name'),
            'celebrate' => fn () => $request->routeIs('workspace.*') && ! $request->routeIs('workspace.welcome.*') && $request->user()?->hasVerifiedEmail()
                ? (bool) $request->session()->pull('celebrate_trial', false)
                : false,
            'appUrl' => rtrim((string) config('app.url'), '/'),
            // Where the restarting screen runs: self-hosted panels only.
            'selfHostedEdition' => Edition::selfHosted(),
            'changelogLinks' => $this->changelogLinks(),
            'dashboardUrl' => Dashboard::root(),
            'workspacesUrl' => NativeApp::workspacesUrl($request),
            'siteOrigin' => $this->siteOrigin($request),
            'openSource' => (bool) config('serveros.open_source'),
            'statusUrl' => filled(config('serveros.status_page')) ? 'https://status.'.config('app.domain') : null,
            'brand' => Brand::shared(),
            'docsUrl' => DocsUrl::home(),
            'feedbackUrl' => Router::has('feedback.index') ? rtrim(route('feedback.index'), '/') : null,
            'auth' => [
                'user' => $request->user(),
            ],
            'workspaces' => $workspaces,
            // Outside a workspace. A page's own `workspace` and `workspaces` replace the shared ones and can be
            // someone else's, so the account menu can't work this out from them.
            'accountSettingsUrl' => function () use ($request, $workspaces): ?string {
                if ($request->user() === null || self::workspacePage($request) !== null) {
                    return null;
                }

                $home = Arr::first($workspaces(), fn (array $workspace) => $workspace['pinnedAt'] !== null) ?? Arr::first($workspaces());

                return $home === null ? route('profile.edit') : $home['url'].'/settings/profile';
            },
            'extensions' => function () use ($request): ?array {
                $workspace = self::workspacePage($request);

                if ($workspace === null) {
                    return null;
                }

                $extensions = app(Extensions::class);

                return [
                    'nav' => $extensions->navFor($workspace, $request->user()),
                    'settings' => $extensions->settingsFor($workspace, $request->user()),
                ];
            },
            'upgrade' => function () use ($request): ?array {
                $workspace = self::workspacePage($request);

                return $workspace === null ? null : app(Extensions::class)->upgradeFor($workspace);
            },
            'workspaceBase' => fn () => ($workspace = self::workspacePage($request)) === null ? null
                : ($request->attributes->has('custom_domain') ? '' : '/'.$workspace->slug),
            'workspaceAccess' => function () use ($request): ?array {
                $workspace = $request->route('workspace');
                $role = $workspace instanceof Workspace && $request->user()
                    ? $workspace->roleOf($request->user())
                    : null;

                return $role === null ? null : [
                    'role' => $role->value,
                    'permissions' => array_map(fn ($permission) => $permission->value, $role->permissions()),
                ];
            },
            'viewingAs' => fn () => Impersonation::active($request) && $request->user()
                ? ['name' => $request->user()->name, 'email' => $request->user()->email, 'admin' => Impersonation::impersonator($request)?->name]
                : null,
            'workspaceTheme' => function () use ($request): ?array {
                $workspace = self::workspacePage($request);

                return $workspace === null || $request->user() === null ? null : app(DashboardTheme::class)->shared($workspace, $request->user(), $request);
            },
            'setupGuide' => fn () => $setupGuide()['guide'] ?? null,
            'setupStepsLeft' => fn () => $setupGuide()['left'] ?? null,
            'rail' => fn () => DashboardRail::for($request),
            'locale' => app()->getLocale(),
            'locales' => config('app.locales'),
            'githubApp' => GitHubApp::enabled(),
            'githubAppSetup' => fn () => $request->routeIs('workspace.*') && ($workspace = $request->route('workspace')) instanceof Workspace
                && GitHubAppSetupController::canManage($request->user(), $workspace),
            'agentsPreview' => (bool) config('serveros.agents'),
            'nativeApp' => NativeApp::is($request),
            'mobileLayout' => fn () => MobileLayout::enabled($request->user()),
            'serverlessEnabled' => (bool) config('serverless.enabled'),
            // Few people use agents, so the sidebar lists them only where there's something on the page.
            'navInUse' => function () use ($request): ?array {
                $workspace = self::workspacePage($request);

                return $workspace === null || $request->user() === null ? null : [
                    'agents' => (bool) config('serveros.agents') && AgentTask::query()->where('workspace_id', $workspace->id)->exists(),
                ];
            },
            'panelVersion' => fn () => $request->user() === null ? null : InstallPing::version(),
            'sidebarOpen' => ! $request->hasCookie('sidebar_state') || $request->cookie('sidebar_state') === 'true',
            'staff' => fn () => [
                'admin' => $request->user()?->can('viewAdmin') === true || StaffTwoFactor::missing($request->user()),
                'sales' => $request->user()?->can('viewSales') === true && Router::has('admin.sales.index'),
            ],
            ...($request->routeIs('admin.*') ? ['adminNav' => fn () => app(Extensions::class)->adminNavFor($request->user())] : []),
        ];

        $extensions = app(Extensions::class)->sharedPropsFor($request);
        // serveros.com fills `changelog` from outside this repo, and so can a package.
        // A self-hosted install without one reads its newest releases from the last
        // update check.
        $releases = Edition::selfHosted() && ! array_key_exists('changelog', $extensions)
            ? ['changelog' => fn () => $this->releaseChangelog($request)]
            : [];

        return [...$shared, ...$releases, ...array_diff_key($extensions, $shared)];
    }

    /**
     * Where What's new sends people for more. serveros.com has its own changelog
     * and feed; a self-hosted install has neither, so it points at the panel's
     * releases on GitHub.
     *
     * @return array{page: string, feed: string}
     */
    private function changelogLinks(): array
    {
        if (Edition::selfHosted()) {
            $releases = 'https://github.com/'.PanelReleases::REPO.'/releases';

            return ['page' => $releases.'/latest', 'feed' => $releases.'.atom'];
        }

        $site = rtrim((string) config('app.url'), '/');

        return ['page' => $site.'/changelog', 'feed' => $site.'/changelog/rss'];
    }

    /**
     * What's new on a self-hosted install: the panel's newest GitHub releases,
     * read from the last update check. Null when there are none, which leaves
     * the dialog on its empty state. There's no unread count: nothing here
     * tracks what a person has seen.
     *
     * @return array{unread: int, latest: list<array<string, mixed>>}|null
     */
    private function releaseChangelog(Request $request): ?array
    {
        $latest = $request->user() === null ? [] : PanelUpdates::whatsNew();

        return $latest === [] ? null : ['unread' => 0, 'latest' => $latest];
    }

    protected function siteOrigin(Request $request): string
    {
        $site = rtrim((string) config('app.url'), '/');
        $domain = (string) config('app.domain');
        $host = $request->getHost();

        if ($domain === '' || ($host !== $domain && ! str_ends_with($host, '.'.$domain))) {
            return $site;
        }

        return (parse_url($site, PHP_URL_SCHEME) ?: 'https').'://'.$request->getHttpHost();
    }

    private static function workspacePage(Request $request): ?Workspace
    {
        $route = $request->route();

        if (! $route instanceof Route || ! Dashboard::isWorkspaceRoute($route)) {
            return null;
        }

        $workspace = $route->parameter('workspace');

        return $workspace instanceof Workspace ? $workspace : null;
    }
}
