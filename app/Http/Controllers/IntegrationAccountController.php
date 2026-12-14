<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\AppElasticNode;
use App\Models\AppLoadBalancer;
use App\Models\Integration;
use App\Models\IntegrationDnsRecord;
use App\Models\IntegrationOperation;
use App\Models\IntegrationServer;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Integrations\Capability;
use App\Support\Integrations\Cloudflare\CloudflareDns;
use App\Support\Integrations\Cloudflare\CloudflareProvider;
use App\Support\Integrations\ConnectField;
use App\Support\Integrations\DockerHub\DockerHubApps;
use App\Support\Integrations\DockerHub\DockerHubProvider;
use App\Support\Integrations\HasAccountPage;
use App\Support\Integrations\HostsRepositories;
use App\Support\Integrations\Incidents\AccountPage;
use App\Support\Integrations\IntegrationCatalogue;
use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\IntegrationProviders;
use App\Support\Integrations\KeepsCredentials;
use App\Support\Integrations\Netbird\NetbirdDevices;
use App\Support\Integrations\Netbird\NetbirdProvider;
use App\Support\Integrations\OpenBao\OpenBaoProvider;
use App\Support\Integrations\OpenBao\SecretReferences;
use App\Support\Integrations\Provider;
use App\Support\Integrations\Servers\ChoosesRegions;
use App\Support\Integrations\Servers\CloudRegions;
use App\Support\Integrations\Servers\CloudServers;
use App\Support\Integrations\Servers\Server;
use App\Support\Integrations\Servers\ServerOperations;
use App\Support\Integrations\Tailscale\TailscaleDevices;
use App\Support\Integrations\Tailscale\TailscaleProvider;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class IntegrationAccountController extends Controller
{
    public function show(Request $request, Workspace $workspace, Integration $integration, CloudServers $clouds): Response
    {
        abort_unless($integration->workspace_id === $workspace->id, 404);
        $provider = $integration->provider();
        Gate::authorize($provider->ability(), $workspace);
        if ($provider instanceof KeepsCredentials && $provider->credentials($integration) === []) {
            $integration->delete();
            abort(404);
        }
        ServerOperations::expireLost();
        $entry = collect(IntegrationCatalogue::all())->firstWhere('key', $provider->key());

        return Inertia::render('workspace/IntegrationShow', [
            'workspace' => $workspace->toPageProps(),
            'integration' => [
                'id' => $integration->id,
                'provider' => $provider->key(),
                'providerName' => $provider->name(),
                'logo' => $entry['logo'] ?? $provider->key(),
                'label' => $integration->label,
                'status' => $integration->status,
                'attention' => $provider->attention($integration) !== null,
                'summary' => $provider->summary($integration),
                'facts' => $provider->facts($integration),
                'lastCheckedAt' => $integration->last_checked_at?->toIso8601String(),
                'lastError' => $integration->last_error,
                'createdAt' => $integration->created_at?->toIso8601String(),
                'createdBy' => $integration->creator?->name,
            ],
            'provider' => $provider->toArray(),
            'usage' => $this->usage($integration, $provider),
            'dependents' => $this->dependents($integration),
            'disconnectChoices' => $provider->disconnectChoices($integration),
            'managesServers' => $provider->managesServers(),
            'canMakeServers' => $provider->can(Capability::CreateServers) && (bool) config('daemon.install_ready'),
            'canImport' => (bool) config('daemon.install_ready'),
            'servers' => $provider->managesServers() ? Inertia::defer(fn () => $this->servers($integration, $clouds)) : null,
            'cloudflare' => $provider instanceof CloudflareProvider ? Inertia::defer(fn () => app(CloudflareDns::class)->accountProps($integration)) : null,
            'projects' => $provider instanceof HostsRepositories ? Inertia::defer(fn () => $provider->projects($integration)) : null,
            'regions' => $provider instanceof ChoosesRegions ? Inertia::defer(fn () => CloudRegions::props($integration, $provider)) : null,
            'tailscale' => $provider instanceof TailscaleProvider ? Inertia::defer(fn () => app(TailscaleDevices::class)->accountProps($integration)) : null,
            'netbird' => $provider instanceof NetbirdProvider ? Inertia::defer(fn () => app(NetbirdDevices::class)->accountProps($integration)) : null,
            'dockerHub' => $provider instanceof DockerHubProvider ? Inertia::defer(fn () => app(DockerHubApps::class)->accountProps($integration)) : null,
            'openBaoPaths' => $provider instanceof OpenBaoProvider ? [
                'paths' => SecretReferences::allowedPaths($integration),
                'stale' => SecretReferences::stalePaths($integration),
                'mount' => (string) ($integration->meta['mount'] ?? ''),
                'kv' => (int) ($integration->meta['kv'] ?? 2) === 1 ? 1 : 2,
            ] : null,
            'account' => $provider instanceof HasAccountPage ? Inertia::defer(fn () => $provider->accountPage($integration)) : null,
            'operations' => $integration->operations()->latest('id')->limit(8)->get()
                ->map(fn (IntegrationOperation $op) => ServerOperations::props($op))->all(),
            ...AccountPage::props($integration, $provider),
        ]);
    }

    #[Audited]
    public function store(Request $request, Workspace $workspace, string $provider, IntegrationProviders $providers, CloudServers $clouds): RedirectResponse
    {
        $built = $providers->find($provider) ?? abort(404);
        abort_if($built->connectPath() !== null, 404);
        Gate::authorize($built->ability(), $workspace);

        if ($request->filled('from') && ($of = $built->reusesTokenOf()) !== null) {
            $other = $workspace->integrations()->where('provider', $of)->whereKey((int) $request->input('from'))->first()
                ?? throw ValidationException::withMessages(['from' => __('That account isn’t connected any more.')]);
            $request->merge(['credentials' => [...(array) $request->input('credentials', []), ...$built->reusedCredentials($other)]]);
        }

        $rules = ['label' => ['nullable', 'string', 'max:80']];
        $names = ['label' => __('name')];
        foreach ($built->fields() as $field) {
            $rules['credentials.'.$field->key] = $field->rules;
            $names['credentials.'.$field->key] = mb_strtolower($field->label);
        }
        $data = $request->validate($rules, [], $names);
        $credentials = array_map(fn ($value) => trim((string) $value), (array) ($data['credentials'] ?? []));
        $fields = $built->fields();
        $first = 'credentials.'.(collect($fields)->first(fn (ConnectField $field) => $field->secret)->key ?? $fields[0]->key ?? 'token');

        if (! $built->multipleAccounts() && $workspace->integrations()->where('provider', $provider)->exists()) {
            throw ValidationException::withMessages([$first => __(':provider is connected already. Disconnect it first to connect another account.', ['provider' => $built->name()])]);
        }
        $unique = function (array $credentials) use ($workspace, $provider, $first): string {
            $fingerprint = Integration::fingerprintOf($provider, $credentials);
            $same = $workspace->integrations()->where('provider', $provider)->where('fingerprint', $fingerprint)->first();
            if ($same !== null) {
                throw ValidationException::withMessages([$first => __('This account is connected already, as :label.', ['label' => $same->label])]);
            }

            return $fingerprint;
        };
        $fingerprint = $unique($credentials);

        try {
            $account = $built->verify($credentials);
        } catch (IntegrationFailed $e) {
            // The details were just sent: the form gets one of the panel's fixed messages, and the log
            // only the kind of failure. Neither gets the provider's words, which can repeat what was typed.
            Log::info('Connecting an integration failed', ['provider' => $provider, 'reason' => $e->reason, 'status' => $e->status]);
            throw ValidationException::withMessages([$e->field === null ? $first : 'credentials.'.$e->field => $e->formMessage($built->name())]);
        }
        if ($account->credentials !== []) {
            $credentials = [...$credentials, ...$account->credentials];
            $fingerprint = $unique($credentials);
        }

        $integration = $workspace->integrations()->create([
            'provider' => $provider,
            'label' => $this->freeLabel($workspace, $provider, trim((string) ($data['label'] ?? '')) ?: $account->label),
            'credentials' => $built instanceof KeepsCredentials ? [] : $credentials,
            'fingerprint' => $fingerprint,
            'meta' => $account->meta,
            'status' => Integration::CONNECTED,
            'last_checked_at' => now(),
            'created_by' => $request->user()->id,
        ]);
        if ($built instanceof KeepsCredentials) {
            $built->keep($integration, $credentials, $request->user());
        }
        Activity::record($workspace, 'integration.connect', $integration->label, null, $request->user(), ['provider' => $built->name()]);
        $built->connected($integration);

        $linked = 0;
        if ($built->managesServers()) {
            try {
                $linked = $clouds->sync($integration)->whereNotNull('machine_id')->count();
            } catch (IntegrationFailed) {
            }
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $linked > 0
            ? trans_choice('Connected :name and linked :count machine.|Connected :name and linked :count machines.', $linked, ['name' => $integration->label, 'count' => $linked])
            : __('Connected :name.', ['name' => $integration->label])]);

        return redirect($workspace->url('/integrations/'.$integration->id.($built->can(Capability::BackupStorage) ? '?setup' : '')));
    }

    #[Audited]
    public function check(Request $request, Workspace $workspace, Integration $integration, CloudServers $clouds): RedirectResponse
    {
        abort_unless($integration->workspace_id === $workspace->id, 404);
        $provider = $integration->provider();
        Gate::authorize($provider->ability(), $workspace);
        $was = $integration->status;

        try {
            $account = $provider->verify($provider instanceof KeepsCredentials ? $provider->credentials($integration) : $integration->credentials);
            $integration->forceFill([
                'meta' => [...($integration->meta ?? []), ...$account->meta],
                'status' => Integration::CONNECTED,
                'last_checked_at' => now(),
                'last_error' => null,
            ])->save();
            if ($provider->managesServers()) {
                $clouds->sync($integration);
            }
            $provider->connected($integration);
            $ok = true;
        } catch (IntegrationFailed $e) {
            CloudServers::failed($integration, $e);
            $ok = false;
        }

        if ($integration->status !== $was) {
            Activity::record($workspace, 'integration.check', $integration->label, null, $request->user(), ['provider' => $provider->name(), 'ok' => $ok]);
        } else {
            AuditContext::nothingChanged();
        }
        Inertia::flash('toast', $ok
            ? ['type' => 'success', 'message' => __(':name works.', ['name' => $integration->label])]
            : ['type' => 'error', 'message' => (string) $integration->last_error]);

        return back();
    }

    #[Audited]
    public function update(Request $request, Workspace $workspace, Integration $integration): RedirectResponse
    {
        abort_unless($integration->workspace_id === $workspace->id, 404);
        Gate::authorize($integration->provider()->ability(), $workspace);
        $data = $request->validate(['label' => ['required', 'string', 'max:80']], [], ['label' => __('name')]);
        $label = trim($data['label']);
        $from = $integration->label;

        if ($label === $from) {
            AuditContext::nothingChanged();

            return back();
        }
        if ($workspace->integrations()->where('provider', $integration->provider)->where('label', $label)->whereKeyNot($integration->id)->exists()) {
            throw ValidationException::withMessages(['label' => __('Another account already has that name.')]);
        }

        $integration->forceFill(['label' => $label])->save();
        Activity::record($workspace, 'integration.rename', $label, null, $request->user(), ['from' => $from, 'provider' => $integration->provider()->name()]);

        return back();
    }

    #[Audited]
    public function destroy(Request $request, Workspace $workspace, Integration $integration): RedirectResponse
    {
        abort_unless($integration->workspace_id === $workspace->id, 404);
        Gate::authorize($integration->provider()->ability(), $workspace);
        $provider = $integration->provider();
        $chosen = array_values(array_intersect(
            array_column($provider->disconnectChoices($integration), 'key'),
            array_map('strval', (array) $request->input('choices', [])),
        ));
        if (($this->dependents($integration) !== [] || $chosen !== []) && $request->string('confirm')->trim()->toString() !== $integration->label) {
            throw ValidationException::withMessages(['confirm' => __('Type :name to disconnect it.', ['name' => $integration->label])]);
        }

        // Its credentials are the only way to delete what it made for apps:
        // disconnecting would leave those servers billing, untracked.
        $billed = AppElasticNode::query()->where('integration_id', $integration->id)->whereIn('state', AppElasticNode::ACTIVE)->count()
            + AppLoadBalancer::query()->where('integration_id', $integration->id)->count();
        if ($billed > 0) {
            throw ValidationException::withMessages(['confirm' => (string) trans_choice('This account still runs :count cloud worker or load balancer for an app. Turn it off in the app’s Scaling tab first, so it’s deleted.|This account still runs :count cloud workers or load balancers for apps. Turn them off in the apps’ Scaling tabs first, so they’re deleted.', $billed, ['count' => $billed])]);
        }

        $machines = $integration->servers()->whereNotNull('machine_id')->count();
        Activity::record($workspace, 'integration.disconnect', $integration->label, null, $request->user(), ['provider' => $provider->name(), 'machines' => $machines, ...($chosen === [] ? [] : ['also' => implode(',', $chosen)])]);
        $done = $provider->disconnectWith($integration, $chosen);
        $integration->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => $done ?? __('Disconnected :name. Nothing changed at :provider.', ['name' => $integration->label, 'provider' => $provider->name()])]);

        return redirect($workspace->url('/integrations'));
    }

    /** @return array{list: list<array<string, mixed>>, error: string|null} */
    private function servers(Integration $integration, CloudServers $clouds): array
    {
        $error = null;
        try {
            $rows = $clouds->sync($integration);
        } catch (IntegrationFailed $e) {
            $error = $e->getMessage();
            $rows = $integration->servers()->with('machine:id,name,provider,icon_path,last_seen_at,disconnected_at')->orderBy('name')->get();
        }
        $making = $integration->operations()->where('kind', ServerOperations::CREATE)->whereIn('state', IntegrationOperation::ACTIVE)->pluck('server_id')->all();

        return [
            'list' => array_values($rows->map(function (IntegrationServer $row) use ($integration, $making): array {
                $server = Server::fromArray($row->details ?? []);

                return [
                    'id' => $row->id,
                    ...$server->toArray(),
                    'can' => array_map(fn (Capability $c) => $c->value, CloudServers::capabilities($integration, $server)),
                    'machine' => $row->machine === null ? null : [
                        'id' => $row->machine->id,
                        'name' => $row->machine->name,
                        'href' => '/machines/'.$row->machine->id,
                    ],
                    'joining' => $row->machine === null && in_array($row->server_id, $making, true),
                ];
            })->all()),
            'error' => $error,
        ];
    }

    /** @return list<string> */
    private function usage(Integration $integration, Provider $provider): array
    {
        if (! $provider->managesServers()) {
            return $provider->usage($integration);
        }
        $linked = $integration->servers()->whereNotNull('machine_id')->with('machine:id,name')->get()->pluck('machine.name')->filter()->sort()->values();
        $made = $integration->operations()->where('kind', ServerOperations::CREATE)->where('state', 'done')->count();
        $out = [];
        $out[] = match ($linked->count()) {
            0 => __('No machine is linked to a server here yet.'),
            1 => __(':machine is linked to its server here.', ['machine' => $linked->first()]),
            2, 3 => __(':machines are linked to their servers here.', ['machines' => $linked->implode(', ')]),
            default => __(':count machines are linked to their servers here.', ['count' => $linked->count()]),
        };
        if ($linked->isNotEmpty()) {
            $out[] = __('On those machines you can resize, restart, power cycle, take snapshots and delete the server from ServerOS.');
        }
        if ($made > 0) {
            $out[] = trans_choice('ServerOS made :count server here.|ServerOS made :count servers here.', $made, ['count' => $made]);
        }

        return array_map('strval', [...$out, ...$provider->usage($integration)]);
    }

    /** @return list<string> */
    private function dependents(Integration $integration): array
    {
        $linked = $integration->servers()->whereNotNull('machine_id')->count();
        $active = $integration->operations()->whereIn('state', IntegrationOperation::ACTIVE)->count();
        $out = [];
        if ($linked > 0) {
            $out[] = (string) trans_choice(':count machine loses resizing, restarts and snapshots from ServerOS.|:count machines lose resizing, restarts and snapshots from ServerOS.', $linked, ['count' => $linked]);
        }
        if ($active > 0) {
            $out[] = (string) trans_choice(':count change in progress stops being followed.|:count changes in progress stop being followed.', $active, ['count' => $active]);
        }
        array_push($out, ...$integration->provider()->dependents($integration));
        $records = IntegrationDnsRecord::query()->where('integration_id', $integration->id)->count();
        if ($records > 0) {
            $out[] = (string) trans_choice(':count DNS record stops being kept pointed at its machine. It stays at Cloudflare.|:count DNS records stop being kept pointed at their machines. They stay at Cloudflare.', $records, ['count' => $records]);
        }

        return $out;
    }

    private function freeLabel(Workspace $workspace, string $provider, string $label): string
    {
        $label = mb_substr($label, 0, 76);
        $taken = $workspace->integrations()->where('provider', $provider)->pluck('label')->all();
        $candidate = $label;
        for ($n = 2; in_array($candidate, $taken, true); $n++) {
            $candidate = "{$label} {$n}";
        }

        return $candidate;
    }
}
