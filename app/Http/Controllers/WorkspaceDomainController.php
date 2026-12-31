<?php

namespace App\Http\Controllers;

use App\Enums\WorkspacePermission;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceDomain;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Auth\GoogleTeamAccess;
use App\Support\ClassicDashboard;
use App\Support\Docs\DocsUrl;
use App\Support\Domains\Cloudflare;
use App\Support\Domains\CustomDomains;
use App\Support\Edition;
use App\Support\Extensions\Extensions;
use App\Support\Workspaces\Dashboard;
use App\Support\WorkspaceSlugs;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class WorkspaceDomainController extends Controller
{
    private const HANDOFF_SECONDS = 60;

    public function show(Request $request, Workspace $workspace, CustomDomains $domains): Response
    {
        foreach ($workspace->domains()->where('state', 'pending')->get() as $pending) {
            if ($pending->checked_at === null || $pending->checked_at->lt(now()->subSeconds(15))) {
                $domains->refresh($pending);
            }
        }
        $rows = $workspace->domains()->get()->keyBy('purpose');
        $fleet = $workspace->fleetStatusPage;

        return Inertia::render('workspace/settings/Domains', [
            'workspace' => $workspace->toPageProps(),
            'allowed' => $workspace->hasCustomDomains(),
            'ready' => Cloudflare::enabled() || CustomDomains::direct(),
            'canChange' => $workspace->allows($request->user(), WorkspacePermission::ManageSettings),
            'cnameTarget' => CustomDomains::target(),
            'subdomain' => Dashboard::host().'/'.$workspace->slug,
            'dashboard' => self::present($rows->get(WorkspaceDomain::DASHBOARD)),
            'status' => self::present($rows->get(WorkspaceDomain::STATUS)),
            'statusPages' => collect([$fleet ? [
                'slug' => $fleet->slug,
                'name' => 'Fleet page ('.($fleet->title ?: $workspace->name).')',
                'live' => $fleet->live(),
                'fleet' => true,
                'public' => (bool) $fleet->public,
                'settingsUrl' => route('workspace.settings.status-page', ['workspace' => $workspace->slug]),
            ] : null])
                ->merge($workspace->machines()->with('statusPage')->get()->filter(fn ($m) => $m->statusPage !== null)
                    ->map(fn ($m) => [
                        'slug' => $m->statusPage->slug,
                        'name' => $m->statusPage->title ?: $m->name,
                        'live' => $m->statusPage->live(),
                        'fleet' => false,
                        'public' => (bool) $m->statusPage->public,
                        'settingsUrl' => route('workspace.machines.settings', ['workspace' => $workspace->slug, 'machine' => $m]).'/status',
                    ]))
                ->filter()->values(),
            'goUrl' => route('workspace.domains.go', ['workspace' => $workspace->slug]),
            'billingUrl' => app(Extensions::class)->upgradeUrl($workspace),
            // The frozen Classic page's link to the guide. The new dashboard's pages read where the docs are from the shared prop with this name.
            ...(ClassicDashboard::chosenBy($request->user()) ? ['docsUrl' => DocsUrl::page('guides', 'custom-domains')] : []),
            ...(CustomDomains::direct() ? ['direct' => true] : []),
        ]);
    }

    #[Audited]
    public function store(Request $request, Workspace $workspace, CustomDomains $domains): RedirectResponse
    {
        $this->authorizeChange($request, $workspace);
        $data = $request->validate([
            'purpose' => ['required', Rule::in([WorkspaceDomain::DASHBOARD, WorkspaceDomain::STATUS])],
            'hostname' => ['nullable', 'string', 'max:253'],
            'path' => ['nullable', 'string', 'max:40'],
            'page' => ['nullable', 'string', 'max:60'],
        ]);

        $hostname = self::cleanHost($data['hostname'] ?? null);
        $path = isset($data['path']) ? trim(strtolower($data['path']), '/ ') : null;
        $purpose = $data['purpose'];

        if ($purpose === WorkspaceDomain::DASHBOARD || $path === null || $path === '') {
            if ($hostname === null) {
                throw ValidationException::withMessages(['hostname' => 'Enter the domain, like ops.example.com.']);
            }
            if (($problem = CustomDomains::hostnameProblem($hostname)) !== null) {
                throw ValidationException::withMessages(['hostname' => $problem]);
            }
            $path = null;
        } else {
            $hostname = null;
            if (preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $path) !== 1 || in_array($path, CustomDomains::RESERVED_PATHS, true)) {
                throw ValidationException::withMessages(['path' => 'Use a short path of letters, numbers and dashes, like status, that the dashboard doesn’t use.']);
            }
        }
        $page = $purpose === WorkspaceDomain::STATUS ? self::page($workspace, $data['page'] ?? null) : null;

        try {
            $domains->connect($workspace, $purpose, $hostname, $path, $page);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages([$hostname !== null ? 'hostname' : 'path' => $e->getMessage()]);
        }

        return back();
    }

    #[Audited]
    public function check(Request $request, Workspace $workspace, WorkspaceDomain $domain, CustomDomains $domains): RedirectResponse
    {
        abort_unless($domain->workspace_id === $workspace->id, 404);
        $this->authorizeChange($request, $workspace);
        if (! $domains->refresh($domain, true)) {
            AuditContext::nothingChanged();
        }

        return back();
    }

    #[Audited]
    public function destroy(Request $request, Workspace $workspace, WorkspaceDomain $domain, CustomDomains $domains): SymfonyResponse
    {
        abort_unless($domain->workspace_id === $workspace->id, 404);
        $this->authorizeChange($request, $workspace);
        $leaving = $domain->purpose === WorkspaceDomain::DASHBOARD && $request->attributes->get('custom_domain') === $domain->hostname;
        $domains->disconnect($domain);
        if ($domain->purpose === WorkspaceDomain::DASHBOARD) {
            $workspace->domains()->where('purpose', WorkspaceDomain::STATUS)->whereNotNull('path')->get()->each(fn ($d) => $domains->disconnect($d));
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Disconnected '.($domain->hostname ?? "/{$domain->path}").'.']);

        return $leaving
            ? Inertia::location(Dashboard::url($workspace->slug, '/settings/domains'))
            : back();
    }

    public function go(Request $request, Workspace $workspace): SymfonyResponse
    {
        $host = CustomDomains::dashboardHostFor($workspace->slug);
        $to = self::localPath($request->query('to'));
        if ($host === null) {
            return redirect($workspace->url($to));
        }

        $token = Str::random(48);
        $carried = [];
        foreach (app(Extensions::class)->signInHooks() as $hooks) {
            $carried = [...$carried, ...$hooks->handoff($request)];
        }
        Cache::put("domain-handoff:{$token}", [
            'user' => $request->user()->id, 'host' => $host, 'to' => $to,
            'ip' => $request->ip(), 'agent' => hash('sha256', (string) $request->userAgent()),
            'via' => $request->session()->get(GoogleTeamAccess::VIA),
            'hd' => $request->session()->get(GoogleTeamAccess::HD),
            ...$carried,
        ], self::HANDOFF_SECONDS);

        return Inertia::location("https://{$host}/_domain/handoff/{$token}");
    }

    public function handoff(Request $request, string $token): RedirectResponse
    {
        $handoff = Cache::pull("domain-handoff:{$token}");
        $host = $request->attributes->get('custom_domain');
        if (! is_array($handoff) || $handoff['host'] !== $host
            || ! hash_equals((string) ($handoff['ip'] ?? ''), (string) $request->ip())
            || ! hash_equals((string) ($handoff['agent'] ?? ''), hash('sha256', (string) $request->userAgent()))) {
            return redirect('/login');
        }

        $user = User::query()->whereKey($handoff['user'])->first();
        if ($user !== null && $user->suspended_at === null) {
            Auth::login($user);
            $request->session()->regenerate();
            $request->session()->put(array_filter([
                GoogleTeamAccess::VIA => is_string($handoff['via'] ?? null) ? $handoff['via'] : null,
                GoogleTeamAccess::HD => is_string($handoff['hd'] ?? null) ? $handoff['hd'] : null,
            ]));
            foreach (app(Extensions::class)->signInHooks() as $hooks) {
                $hooks->receiveHandoff($request, $handoff, $user);
            }
        }

        return redirect(self::localPath($handoff['to']));
    }

    public function tlsCheck(Request $request): SymfonyResponse
    {
        abort_unless(in_array($request->server->get('REMOTE_ADDR'), ['127.0.0.1', '::1'], true), 404);
        $allowed = self::serves(strtolower((string) $request->query('domain')));

        return response($allowed ? 'ok' : 'denied', $allowed ? 200 : 404);
    }

    /** Whether a name is one the panel answers on: its own, a workspace's, or a domain a workspace added. */
    public static function serves(string $domain): bool
    {
        $ours = (string) config('app.domain');

        return $domain === Dashboard::host()
            || (Edition::selfHosted() ? self::selfHostedServes($domain, $ours) : ($domain === $ours || str_ends_with($domain, ".{$ours}")))
            || WorkspaceDomain::query()->where('hostname', $domain)->whereIn('state', ['pending', 'active'])->exists();
    }

    private static function selfHostedServes(string $domain, string $ours): bool
    {
        if ($ours === '' || $domain === $ours) {
            return $ours !== '';
        }
        if (! str_ends_with($domain, ".{$ours}")) {
            return false;
        }
        $label = substr($domain, 0, -strlen(".{$ours}"));
        if (in_array($label, ['docs', 'feedback'], true)) {
            return true;
        }
        if ($label === 'status') {
            return filled(config('serveros.status_page'));
        }

        return preg_match(WorkspaceSlugs::PATTERN, $label) === 1
            && Workspace::query()->where('slug', $label)->exists();
    }

    private function authorizeChange(Request $request, Workspace $workspace): void
    {
        Gate::authorize('manageSettings', $workspace);
        if (! $workspace->hasCustomDomains()) {
            throw ValidationException::withMessages(['hostname' => Edition::selfHosted() ? 'Your own domains need a ServerOS license.' : 'Your own domains come with Scale.']);
        }
    }

    /** @return array<string, mixed>|null */
    private static function present(?WorkspaceDomain $domain): ?array
    {
        if ($domain === null) {
            return null;
        }
        $dashboard = $domain->workspace->domains()->where('purpose', WorkspaceDomain::DASHBOARD)->value('hostname');

        return [
            'id' => $domain->id,
            'hostname' => $domain->hostname,
            'path' => $domain->path,
            'page' => $domain->status_page_slug,
            'state' => $domain->state,
            'records' => $domain->verification['records'] ?? [],
            'error' => $domain->error,
            'checkedAt' => $domain->checked_at?->toIso8601String(),
            'url' => match (true) {
                $domain->hostname !== null => "https://{$domain->hostname}",
                $dashboard !== null => "https://{$dashboard}/{$domain->path}",
                default => null,
            },
        ];
    }

    private static function page(Workspace $workspace, ?string $slug): ?string
    {
        $fleet = $workspace->fleetStatusPage?->slug;
        if ($slug === null || $slug === '' || $slug === $fleet) {
            if ($fleet === null) {
                throw ValidationException::withMessages(['page' => 'Set up the fleet status page first, in Settings › Status page, or pick a machine’s page.']);
            }

            return null;
        }
        $mine = $workspace->machines()->whereHas('statusPage', fn ($q) => $q->where('slug', $slug))->exists();
        if (! $mine) {
            throw ValidationException::withMessages(['page' => 'That status page isn’t in this workspace.']);
        }

        return $slug;
    }

    private static function cleanHost(?string $value): ?string
    {
        $value = strtolower(trim((string) $value));
        $value = (string) preg_replace('#^[a-z]+://#', '', $value);
        $value = trim((string) strtok($value, '/?#'), '. ');
        $value = (string) preg_replace('/:\d+$/', '', $value);

        return $value === '' ? null : $value;
    }

    // Local paths only: "//host" would redirect off-site.
    private static function localPath(mixed $to): string
    {
        $to = is_string($to) ? $to : '/';

        return str_starts_with($to, '/') && ! str_starts_with($to, '//') ? $to : '/';
    }
}
