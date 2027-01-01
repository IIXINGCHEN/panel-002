<?php

namespace App\Http\Controllers;

use App\Enums\MachineEnvironment;
use App\Http\Resources\MachineResource;
use App\Models\Activity;
use App\Models\Machine;
use App\Models\MachineMove;
use App\Models\MachinePolicy;
use App\Models\Monitor;
use App\Models\StatusPage;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Audit\NotAudited;
use App\Support\DaemonFacts;
use App\Support\DaemonGatewayClient;
use App\Support\DaemonJobQueue;
use App\Support\DaemonUpdates;
use App\Support\Extensions\Extensions;
use App\Support\Integrations\Servers\CloudServers;
use App\Support\Integrations\Tailscale\TailscaleDevices;
use App\Support\Logs\LogSkipRules;
use App\Support\Machines\CloudflareTunnel;
use App\Support\Machines\MachineDataEraser;
use App\Support\Machines\MachineMetadata;
use App\Support\Machines\MachineMoves;
use App\Support\Machines\MachineName;
use App\Support\Machines\MachinePolicies;
use App\Support\StatusPages\StatusReport;
use App\Support\Tags\Tags;
use App\Support\Traffic\TrafficSwitch;
use App\Support\Updates\DaemonNotes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

class MachineSettingsController extends Controller
{
    public function show(Request $request, Workspace $workspace, Machine $machine): Response
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);

        $page = $machine->statusPage ?? $this->draft($machine);
        $report = new StatusReport($page);
        $config = $page->services ?? [];
        $inventory = array_filter($machine->inventory['services'] ?? [], fn ($s) => is_array($s) && is_string($s['key'] ?? null));
        $suggested = StatusReport::friendlyNames(array_column(array_map(fn (array $s) => [$s['key'], (string) $s['name']], $inventory), 1, 0));

        return Inertia::render('workspace/MachineSettings', [
            'workspace' => $workspace->toPageProps(),
            'machine' => (new MachineResource($machine))->resolve(),
            'canManage' => Gate::allows('manageMachines', $workspace),
            'rented' => app(Extensions::class)->isRented($machine),
            'moveTargets' => Gate::allows('manageMachines', $workspace)
                ? $workspace->machines()->whereKeyNot($machine->id)->orderBy('name')->get(['id', 'name'])
                    ->map(fn (Machine $m) => ['id' => $m->id, 'name' => $m->name])->values()
                : [],
            'move' => ! Gate::allows('manageMachines', $workspace)
                || ($move = MachineMove::query()->where('from_machine_id', $machine->id)->latest('id')->first()) === null
                || ($move->finished_at !== null && $move->finished_at->lt(now()->subDays(7))) ? null : MachineMoves::present($move),
            'movesEnabled' => MachineMoves::enabled($request->user()),
            'deployEnabled' => (bool) config('daemon.commands_enabled') && filled(config('daemon.gateway_internal_url')),
            'detected' => [
                'provider' => DaemonFacts::provider($machine->facts ?? []),
                'region' => MachineMetadata::detectedRegion($machine),
                'tier' => is_string($machine->facts['hosting']['instance_type'] ?? null) ? $machine->facts['hosting']['instance_type'] : null,
            ],
            'providers' => MachineMetadata::inUse($workspace)['providers'],
            'tags' => Tags::forPage($workspace),
            'updatesWaiting' => (int) $machine->updates_count,
            'policy' => $this->policyProps($workspace, $machine),
            'tunnel' => CloudflareTunnel::offered() ? [
                'supported' => CloudflareTunnel::supported($machine),
                'since' => 'v'.config('daemon.tunnel_since'),
                'current' => $machine->tunnel,
                'target' => CloudflareTunnel::target($machine),
                'changing' => CloudflareTunnel::changing($machine)?->id,
            ] : null,
            'traffic' => TrafficSwitch::props($machine),
            'cloudServer' => Gate::allows('manageMachines', $workspace) ? CloudServers::machineProps($machine) : null,
            'tailnet' => Gate::allows('manageMachines', $workspace) ? TailscaleDevices::machineProps($machine) : null,
            'logSkip' => [
                'available' => DaemonJobQueue::canSkipLogs($machine),
                'since' => 'v'.config('daemon.log_skip_since'),
                'rules' => $machine->log_skip ?? LogSkipRules::none(),
            ],
            'statusPage' => [
                'exists' => $page->exists,
                'enabled' => $page->enabled,
                'public' => $page->public,
                'slug' => $page->slug,
                'title' => $page->title,
                'pageTitle' => $page->page_title,
                'iconUrl' => $page->iconUrl(),
                'faviconUrl' => $page->faviconUrl(),
                'description' => $page->description,
                'includeNew' => $page->include_new,
                'showUptime' => $page->show_uptime,
                'notice' => $page->notice,
                'noticeKind' => $page->notice_kind ?? 'info',
                'url' => self::onMainDomain(route('status.show', $page->slug, false)),
                'badgeUrl' => self::onMainDomain(route('status.badge', $page->slug, false)),
                'jsonUrl' => self::onMainDomain(route('status.json', $page->slug, false)),
                'subscribers' => $page->exists ? $page->subscribers()->whereNotNull('confirmed_at')->count() : 0,
                'services' => array_values(array_map(fn (array $service) => [
                    'key' => $service['key'],
                    'name' => $service['name'],
                    'kind' => $service['kind'] ?? 'other',
                    'image' => $service['details']['image'] ?? null,
                    'status' => $service['status'] ?? 'unknown',
                    'shown' => $config[$service['key']]['shown'] ?? $page->include_new,
                    'quiet' => (bool) ($config[$service['key']]['quiet'] ?? false),
                    'label' => $config[$service['key']]['label'] ?? null,
                    'suggested' => $suggested[$service['key']] ?? StatusReport::friendlyName((string) $service['name']),
                ], $inventory)),
                'monitors' => $report->allMonitors()->map(fn (Monitor $monitor) => [
                    'key' => 'monitor:'.$monitor->id,
                    'id' => $monitor->id,
                    'name' => $monitor->name,
                    'target' => $monitor->target(),
                    'status' => $monitor->status,
                    'shown' => $config['monitor:'.$monitor->id]['shown'] ?? $page->include_new,
                    'quiet' => (bool) ($config['monitor:'.$monitor->id]['quiet'] ?? false),
                    'label' => $config['monitor:'.$monitor->id]['label'] ?? null,
                ])->values(),
                'preview' => $report->toArray(),
            ],
            'collectedData' => Inertia::optional(fn () => app(MachineDataEraser::class)->summary($machine)),
            'skippedLogs' => Inertia::optional(fn () => self::skippedLogs($machine)),
            'planAllows' => $workspace->hasStatusPages(),
            'environments' => array_map(fn (MachineEnvironment $e) => $e->value, MachineEnvironment::cases()),
        ]);
    }

    #[Audited]
    public function updatePolicy(Request $request, Workspace $workspace, Machine $machine): RedirectResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        $data = $request->validate([
            'policy' => ['nullable', 'integer', Rule::exists('machine_policies', 'id')->where('workspace_id', $workspace->id)],
        ]);

        $before = MachinePolicies::for($machine);
        $machine->forceFill(['machine_policy_id' => $data['policy'] ?? null])->save();
        $machine->unsetRelation('policy');
        $after = MachinePolicies::for($machine);
        if ($machine->wasChanged('machine_policy_id')) {
            Activity::record($workspace, 'machine.policy', $machine->name, $machine, meta: ['from' => $before->name, 'to' => $after->name]);
        } else {
            AuditContext::nothingChanged();
        }
        if ($before->id !== $after->id) {
            MachinePolicies::sync($machine);
        }

        return back();
    }

    #[Audited]
    public function installUpdate(Workspace $workspace, Machine $machine, DaemonUpdates $updates): RedirectResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);

        try {
            $release = $updates->install($machine);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['update' => $e->getMessage()]);
        }
        Activity::record($workspace, 'machine.daemon_update', $machine->name, $machine, meta: ['from' => $machine->daemon_version, 'to' => $release->version]);
        Inertia::flash('toast', ['type' => 'success', 'message' => __(':name is updating to :version. It reconnects by itself in a minute or so.', ['name' => $machine->name, 'version' => $release->version])]);

        return back();
    }

    #[Audited]
    public function updateLogSkip(Request $request, Workspace $workspace, Machine $machine, DaemonGatewayClient $gateway): RedirectResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        $request->validate([
            'services' => ['present', 'array'],
            'services.*' => ['nullable', 'string'],
            'patterns' => ['present', 'array'],
            'patterns.*.service' => ['nullable', 'string'],
            'patterns.*.pattern' => ['nullable', 'string'],
        ]);
        $rules = LogSkipRules::fromInput($request->only('services', 'patterns'));

        if (! DaemonJobQueue::canSkipLogs($machine)) {
            throw ValidationException::withMessages(['services' => 'This machine’s daemon is too old to skip logs. It updates itself, or run “sudo serverosd update” on the server.']);
        }

        try {
            $gateway->control($machine, ['type' => 'reconfigure', 'log_skip' => $rules]);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['services' => $e->getMessage().' Try again once it’s online.']);
        }

        $before = $machine->log_skip ?? LogSkipRules::none();
        if ($before === $rules) {
            AuditContext::nothingChanged();

            return back();
        }
        $machine->forceFill(['log_skip' => $rules])->save();
        Activity::record($workspace, 'machine.log_skip', $machine->name, $machine, meta: [
            'services' => count($rules['services']),
            'patterns' => count($rules['patterns']),
        ]);

        $added = LogSkipRules::added($before, $rules);
        $services = MachineDataEraser::skippedServices($machine, $added['services']);
        $patterns = $added['patterns'] !== [] && MachineDataEraser::storedLogLines($machine) > 0;
        if ($services !== [] || $patterns) {
            Inertia::flash('logSkipOffer', [
                'services' => $services,
                'lines' => array_sum(array_column($services, 'lines')),
                'patterns' => $patterns,
            ]);
        }

        return back();
    }

    #[Audited]
    public function update(Request $request, Workspace $workspace, Machine $machine): RedirectResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', MachineName::rule()],
            'environment' => ['required', Rule::enum(MachineEnvironment::class)],
            'provider' => ['sometimes', 'nullable', 'string', 'max:60'],
            'region' => ['sometimes', 'nullable', 'string', 'max:60'],
            'tier' => ['sometimes', 'nullable', 'string', 'max:60'],
            'tags' => ['sometimes', 'nullable', 'array', 'max:'.Tags::MAX_PER_RESOURCE],
            'tags.*' => ['required'],
        ]);

        $machine->forceFill([
            'name' => trim($data['name']),
            'environment' => MachineEnvironment::from($data['environment']),
        ]);
        if ($machine->isDirty('name')) {
            Activity::record($workspace, 'machine.rename', $machine->name, $machine, meta: ['from' => $machine->getOriginal('name')]);
        }
        if ($machine->isDirty('environment')) {
            Activity::record($workspace, 'machine.environment', $machine->name, $machine, meta: ['to' => $machine->environment->value]);
        }

        $metadata = array_intersect_key($data, array_flip(['provider', 'region', 'tier']));
        $tags = array_key_exists('tags', $data) ? Tags::resolve($workspace, $data['tags'] ?? [], create: true) : null;
        $changed = MachinePolicies::whileChanging($workspace, [$machine->id], function () use ($workspace, $machine, $metadata, $tags) {
            $changed = MachineMetadata::apply($machine, $metadata);
            $machine->save();
            if ($tags !== null && Tags::change($workspace, 'machine', [$machine->id], set: $tags) > 0) {
                $changed[] = 'tags';
            }

            return $changed;
        });
        if ($changed !== []) {
            Activity::record($workspace, 'machine.metadata', $machine->name, $machine, meta: ['fields' => $changed]);
        }
        if (! $machine->wasChanged(['name', 'environment']) && $changed === []) {
            AuditContext::nothingChanged();
        }

        return back();
    }

    #[Audited]
    public function updateStatusPage(Request $request, Workspace $workspace, Machine $machine): RedirectResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);

        $page = $machine->statusPage ?? $this->draft($machine);

        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'public' => ['required', 'boolean'],
            'slug' => ['required', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('status_pages', 'slug')->ignore($page->id), Rule::unique('workspace_status_pages', 'slug')],
            'title' => ['nullable', 'string', 'max:80'],
            'page_title' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:280'],
            'include_new' => ['required', 'boolean'],
            'show_uptime' => ['required', 'boolean'],
            'notice' => ['nullable', 'string', 'max:500'],
            'notice_kind' => ['nullable', Rule::in(StatusPage::NOTICE_KINDS)],
            'services' => ['present', 'array', 'list', 'max:500'],
            'services.*.key' => ['required', 'string', 'max:300'],
            'services.*.shown' => ['required', 'boolean'],
            'services.*.label' => ['nullable', 'string', 'max:60'],
            'services.*.quiet' => ['sometimes', 'boolean'],
            'services.*.section' => ['sometimes', 'nullable', 'string', 'max:60'],
        ], [
            'slug.regex' => 'Use lowercase letters, numbers and single dashes.',
            'slug.unique' => 'That address is taken.',
        ]);

        if ($data['enabled'] && ! $workspace->hasStatusPages()) {
            return back()->withErrors(['enabled' => 'Status pages come with Pro. Choose Pro or Scale to turn one on.']);
        }

        $services = [];
        foreach ($data['services'] as $service) {
            $label = trim((string) ($service['label'] ?? ''));
            $services[$service['key']] = ['shown' => (bool) $service['shown'], 'label' => $label === '' ? null : $label];
            if ($service['shown'] && ($service['quiet'] ?? false)) {
                $services[$service['key']]['quiet'] = true;
            }
            $section = array_key_exists('section', $service) ? $service['section'] : ($page->services[$service['key']]['section'] ?? null);
            $section = trim((string) $section);
            if ($section !== '' && str_starts_with($service['key'], 'monitor:')) {
                $services[$service['key']]['section'] = $section;
            }
        }

        $page->fill([
            'enabled' => $data['enabled'],
            'public' => $data['public'],
            'slug' => $data['slug'],
            'title' => filled($data['title'] ?? null) ? trim($data['title']) : null,
            'page_title' => filled($data['page_title'] ?? null) ? trim($data['page_title']) : null,
            'description' => filled($data['description'] ?? null) ? trim($data['description']) : null,
            'include_new' => $data['include_new'],
            'show_uptime' => $data['show_uptime'],
            'notice' => filled($data['notice'] ?? null) ? trim($data['notice']) : null,
            'notice_kind' => filled($data['notice'] ?? null) ? ($data['notice_kind'] ?? 'info') : null,
            'services' => $services,
        ]);
        $page->machine_id = $machine->id;
        $wasLive = (bool) $page->getOriginal('enabled');
        $page->save();
        Activity::record($workspace, match (true) {
            $page->enabled && ! $wasLive => 'status_page.publish',
            ! $page->enabled && $wasLive => 'status_page.unpublish',
            default => 'status_page.update',
        }, $page->title ?: $machine->name, $machine);

        return back();
    }

    #[Audited]
    public function updateStatusImage(Request $request, Workspace $workspace, Machine $machine, string $kind): RedirectResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        $request->validate([$kind => StatusPage::brandingImageRules($kind)]);

        $page = $machine->statusPage ?? $this->draft($machine);
        $page->storeBrandingImage($kind, $request->file($kind));
        Activity::record($workspace, 'status_page.update', $page->title ?: $machine->name, $machine);

        return back();
    }

    #[Audited]
    public function destroyStatusImage(Workspace $workspace, Machine $machine, string $kind): RedirectResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);

        if ($machine->statusPage?->removeBrandingImage($kind)) {
            Activity::record($workspace, 'status_page.update', $machine->statusPage->title ?: $machine->name, $machine);
        } else {
            AuditContext::nothingChanged();
        }

        return back();
    }

    /** @return array<string, mixed> */
    private function policyProps(Workspace $workspace, Machine $machine): array
    {
        ['policy' => $policy, 'from' => $from] = MachinePolicies::resolve($machine);
        $release = DaemonUpdates::available($machine);

        return [
            'current' => $policy->toPageProps(),
            'from' => $from,
            'rule' => $from === 'rule' ? MachinePolicies::describeRule($machine->workspace, collect($policy->applies_to ?? [])->first(fn (array $rule) => MachineMetadata::matches($machine, $rule['field'], $rule['value']))) : null,
            'choice' => $machine->machine_policy_id,
            'options' => $workspace->machinePolicies()->orderByDesc('is_default')->orderBy('name')->get()
                ->map(fn (MachinePolicy $p) => ['id' => $p->id, 'name' => $p->name, 'isDefault' => $p->is_default])->values(),
            'pending' => $machine->policy_pending,
            'supported' => DaemonJobQueue::canFollowPolicy($machine),
            'since' => 'v'.config('daemon.policy_since'),
            'daemon' => [
                'version' => $machine->daemon_version,
                'available' => $release?->version,
                'notesUrl' => $release?->notes_url,
                'notes' => $release !== null
                    ? DaemonNotes::between($machine->daemon_version, $release->version)
                    : ($machine->daemon_version !== null ? DaemonNotes::between(null, $machine->daemon_version) : []),
                'compareUrl' => $release !== null && preg_match('/^v?\d+\.\d+\.\d+/', (string) $machine->daemon_version) === 1
                    ? 'https://github.com/serveroshq/daemon/compare/v'.ltrim((string) $machine->daemon_version, 'v').'...'.$release->version
                    : null,
                'pinned' => $policy->updates === 'pinned' ? $policy->pinned_version : null,
                'online' => $machine->isOnline(),
            ],
        ];
    }

    /** @return list<array{rule: string, services: list<array{service: string, lines: int}>}> */
    private static function skippedLogs(Machine $machine): array
    {
        $rules = ($machine->log_skip ?? LogSkipRules::none())['services'];
        $stored = MachineDataEraser::skippedServices($machine, $rules);

        return array_map(fn (string $rule) => [
            'rule' => $rule,
            'services' => array_values(array_filter($stored, fn (array $s) => LogSkipRules::matchesService($rule, $s['service']))),
        ], $rules);
    }

    private static function onMainDomain(string $path): string
    {
        return rtrim((string) config('app.url'), '/').$path;
    }

    private function draft(Machine $machine): StatusPage
    {
        return StatusPage::draftFor($machine);
    }

    #[NotAudited('Cosmetic')]
    public function updateIcon(Request $request, Workspace $workspace, Machine $machine): RedirectResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        $request->validate(['icon' => ['required', 'image', 'mimes:png,jpg,jpeg,webp,gif', 'max:2048', 'dimensions:max_width=4000,max_height=4000']]);

        $previous = $machine->icon_path;
        $machine->forceFill(['icon_path' => $request->file('icon')->store('machine-icons', 'public')])->save();
        if ($previous !== null) {
            Storage::disk('public')->delete($previous);
        }

        return back();
    }

    #[NotAudited('Cosmetic')]
    public function destroyIcon(Workspace $workspace, Machine $machine): RedirectResponse
    {
        abort_unless($machine->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);

        if ($machine->icon_path !== null) {
            Storage::disk('public')->delete($machine->icon_path);
            $machine->forceFill(['icon_path' => null])->save();
        }

        return back();
    }
}
