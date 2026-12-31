<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\Machine;
use App\Models\OtelCollector;
use App\Models\OtelDestination;
use App\Models\Tag;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Edition;
use App\Support\Integrations\IntegrationFailed;
use App\Support\Integrations\PinnedAddress;
use App\Support\Machines\MachineMetadata;
use App\Support\Machines\MachinePolicies;
use App\Support\Otel\Collectors;
use App\Support\Otel\Otlp;
use App\Support\Otel\PanelEvents;
use App\Support\Otel\Sender;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

class TelemetryController extends Controller
{
    private const int MOST_HEADERS = 10;

    public function index(Request $request, Workspace $workspace): Response
    {
        /** @var User $user */
        $user = $request->user();
        $machines = $workspace->machines()->whereNotNull('uid')->with(['tags', 'otelCollector.job'])->orderBy('name')->get();
        $destinations = $workspace->otelDestinations()->orderBy('name')->get();
        $tags = $workspace->tags()->orderBy('name')->get(['id', 'name']);

        return Inertia::render('workspace/Telemetry', [
            'workspace' => $workspace->toPageProps(),
            'destinations' => $destinations->map(fn (OtelDestination $destination) => $this->destination($destination, $machines, $tags))->values(),
            'machines' => $machines->map(fn (Machine $machine) => [
                'id' => $machine->id,
                'name' => $machine->name,
                'provider' => $machine->provider,
                'online' => $machine->isOnline(),
                'docker' => $machine->hasDocker() !== false,
                'canTrace' => Collectors::canTrace($machine),
                'collector' => $this->collector($machine->otelCollector, $destinations, $machine),
            ])->values(),
            'tags' => $tags->map(fn (Tag $tag) => ['id' => $tag->id, 'name' => $tag->name])->values(),
            'canManage' => $user->can('manageSettings', $workspace),
            'canDeploy' => $user->can('manageMachines', $workspace),
            'panel' => ['shown' => PanelEvents::allowed(), 'allowed' => Edition::installAdmin($user, $workspace)],
            'keeps' => ['days' => (int) config('otel.keep_days'), 'percent' => (int) config('otel.sample_percent'), 'slowMs' => (int) config('otel.slow_ms')],
            'limit' => (int) config('otel.destinations'),
        ]);
    }

    /** Saves a new destination, once it has taken one of everything it's meant to get. */
    #[Audited]
    public function store(Request $request, Workspace $workspace, Sender $sender): RedirectResponse
    {
        Gate::authorize('manageSettings', $workspace);
        if ($workspace->otelDestinations()->count() >= (int) config('otel.destinations')) {
            throw ValidationException::withMessages(['endpoint' => __('This workspace already sends to :count places. Remove one first.', ['count' => (int) config('otel.destinations')])]);
        }
        $destination = $workspace->otelDestinations()->make();
        $this->fill($request, $workspace, $destination, $sender);
        Activity::record($workspace, 'telemetry.add', $destination->name, meta: ['host' => PinnedAddress::host($destination->endpoint)]);
        Inertia::flash('toast', ['type' => 'success', 'message' => __(':host took it. Sending starts within a minute.', ['host' => PinnedAddress::host($destination->endpoint)])]);

        return back();
    }

    #[Audited]
    public function update(Request $request, Workspace $workspace, int $destination, Sender $sender): RedirectResponse
    {
        Gate::authorize('manageSettings', $workspace);
        $found = $this->find($workspace, $destination);
        $this->fill($request, $workspace, $found, $sender);
        Activity::record($workspace, 'telemetry.update', $found->name, meta: ['host' => PinnedAddress::host($found->endpoint)]);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Saved.')]);

        return back();
    }

    #[Audited]
    public function pause(Request $request, Workspace $workspace, int $destination, Collectors $collectors): RedirectResponse
    {
        Gate::authorize('manageSettings', $workspace);
        $paused = $request->boolean('paused');
        $found = $this->find($workspace, $destination);
        if ($found->paused === $paused) {
            AuditContext::nothingChanged();

            return back();
        }
        // Back on: from now, not everything since it was paused.
        $found->forceFill(['paused' => $paused, 'cursors' => $paused ? $found->cursors : null])->save();
        PanelEvents::changed();
        $collectors->sync($workspace);
        Activity::record($workspace, $paused ? 'telemetry.pause' : 'telemetry.resume', $found->name);

        return back();
    }

    /** Sends one of everything again, to see it arrive at the other end. */
    #[Audited]
    public function test(Workspace $workspace, int $destination, Sender $sender): RedirectResponse
    {
        Gate::authorize('manageSettings', $workspace);
        $found = $this->find($workspace, $destination);
        try {
            $sender->test($found);
            Activity::record($workspace, 'telemetry.test', $found->name, meta: ['host' => PinnedAddress::host($found->endpoint)]);
            Inertia::flash('toast', ['type' => 'success', 'message' => __(':host took it. Look for “ServerOS connected”.', ['host' => PinnedAddress::host($found->endpoint)])]);
        } catch (IntegrationFailed $e) {
            AuditContext::nothingChanged();
            Inertia::flash('toast', ['type' => 'error', 'message' => $e->formMessage(PinnedAddress::host($found->endpoint))]);
        }

        return back();
    }

    #[Audited]
    public function destroy(Workspace $workspace, int $destination, Collectors $collectors): RedirectResponse
    {
        Gate::authorize('manageSettings', $workspace);
        $found = $this->find($workspace, $destination);
        $found->delete();
        PanelEvents::changed();
        $collectors->sync($workspace);
        Activity::record($workspace, 'telemetry.remove', $found->name, meta: ['host' => PinnedAddress::host($found->endpoint)]);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Removed. Nothing more is sent there.')]);

        return back();
    }

    /** Turns app traces on for the machines picked, or changes whether they have the tracer. */
    #[Audited]
    public function turnOn(Request $request, Workspace $workspace, Collectors $collectors): RedirectResponse
    {
        Gate::authorize('manageMachines', $workspace);
        /** @var User $user */
        $user = $request->user();
        $tracer = $request->validate(['tracer' => ['required', 'boolean']])['tracer'];
        $failed = [];
        $done = 0;
        foreach ($this->picked($request, $workspace) as $machine) {
            $was = $machine->otelCollector;
            if ($was !== null && $was->tracer === (bool) $tracer && $was->error === null && $was->job?->state !== 'failed') {
                continue;
            }
            try {
                $collectors->turnOn($machine, $user, (bool) $tracer);
                Activity::record($workspace, 'telemetry.collector_on', $machine->name, $machine, meta: ['tracer' => (bool) $tracer]);
                $done++;
            } catch (RuntimeException $e) {
                $failed[] = $e->getMessage();
            }
        }

        return $this->finished($done, $failed, $done === 1 ? __('Setting up the collector. It takes about a minute.') : __('Setting up the collector on :count machines. It takes about a minute.', ['count' => $done]));
    }

    #[Audited]
    public function turnOff(Request $request, Workspace $workspace, Collectors $collectors): RedirectResponse
    {
        Gate::authorize('manageMachines', $workspace);
        /** @var User $user */
        $user = $request->user();
        $failed = [];
        $done = 0;
        foreach ($this->picked($request, $workspace) as $machine) {
            if ($machine->otelCollector === null) {
                continue;
            }
            try {
                $collectors->turnOff($machine->otelCollector, $user);
                Activity::record($workspace, 'telemetry.collector_off', $machine->name, $machine);
                $done++;
            } catch (RuntimeException $e) {
                $failed[] = $e->getMessage();
            }
        }

        return $this->finished($done, $failed, __('Removing the collector. Apps deployed since keep running, and stop sending traces from their next deploy.'));
    }

    /** @param  list<string>  $failed */
    private function finished(int $done, array $failed, string $message): RedirectResponse
    {
        if ($done === 0) {
            AuditContext::nothingChanged();
        }
        if ($failed !== []) {
            Inertia::flash('toast', ['type' => 'error', 'message' => implode(' ', array_slice(array_unique($failed), 0, 2)).(count($failed) > 2 ? ' '.__('And :count more.', ['count' => count($failed) - 2]) : '')]);
        } elseif ($done > 0) {
            Inertia::flash('toast', ['type' => 'success', 'message' => $message]);
        }

        return back();
    }

    /** @return iterable<Machine> */
    private function picked(Request $request, Workspace $workspace): iterable
    {
        $ids = $request->validate(['machines' => ['required', 'array', 'min:1', 'max:200'], 'machines.*' => ['integer']])['machines'];

        return $workspace->machines()->whereNotNull('uid')->whereKey($ids)->with(['tags', 'otelCollector.job'])->orderBy('name')->get();
    }

    private function find(Workspace $workspace, int $destination): OtelDestination
    {
        return $workspace->otelDestinations()->whereKey($destination)->firstOrFail();
    }

    private function fill(Request $request, Workspace $workspace, OtelDestination $destination, Sender $sender): void
    {
        $given = $request->input('headers');
        if (is_array($given)) {
            $request->merge(['headers' => array_map(fn ($header) => is_array($header) && is_string($header['name'] ?? null) ? [...$header, 'name' => strtolower(trim($header['name']))] : $header, $given)]);
        }
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:80'],
            'endpoint' => ['required', 'string', 'max:500'],
            'headers' => ['present', 'array', 'max:'.self::MOST_HEADERS],
            'headers.*.name' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/', Rule::notIn(Otlp::OWN_HEADERS)],
            'headers.*.value' => ['nullable', 'string', 'max:4000', 'not_regex:/[\r\n\0]/'],
            'traces' => ['required', 'boolean'],
            'metrics' => ['required', 'boolean'],
            'logs' => ['required', 'boolean'],
            'panel' => ['sometimes', 'boolean'],
            'rules' => ['present', 'array', 'max:50'],
            'rules.*.field' => ['required', 'string', Rule::in(['machine', 'tag', ...MachineMetadata::BUILT_IN])],
            'rules.*.value' => ['required', 'max:100'],
        ], ['headers.*.name.regex' => __('A header’s name is letters, numbers and dashes, like x-api-key.'), 'headers.*.name.not_in' => __('ServerOS sets that header itself.')]);

        $endpoint = PinnedAddress::normalise($data['endpoint'], '#/v1/(traces|metrics|logs)$#')
            ?? throw ValidationException::withMessages(['endpoint' => Edition::selfHosted()
                ? __('That isn’t an address ServerOS can send to. Use the OTLP HTTP one, like https://otlp.example.com or http://10.0.0.5:4318.')
                : __('That isn’t an address ServerOS can send to. Use the OTLP HTTP one, starting with https://.')]);
        if (! $data['traces'] && ! $data['metrics'] && ! $data['logs']) {
            throw ValidationException::withMessages(['traces' => __('Pick at least one thing to send.')]);
        }

        // A header left empty keeps the value it has, but only for the same place: a new address never gets the old one's key.
        $was = $destination->exists && $destination->endpoint === $endpoint ? ($destination->headers ?? []) : [];
        $headers = [];
        foreach ($data['headers'] as $i => $header) {
            $name = $header['name'];
            $value = trim((string) ($header['value'] ?? ''));
            $value = $value === '' ? ($was[$name] ?? '') : $value;
            if ($value === '') {
                throw ValidationException::withMessages(["headers.{$i}.value" => $destination->exists && $was === [] && ($destination->headers ?? []) !== []
                    ? __('The address changed, so give :name again.', ['name' => $header['name']])
                    : __('Give :name a value.', ['name' => $header['name']])]);
            }
            $headers[$name] = $value;
        }

        /** @var User $user */
        $user = $request->user();
        $panel = (bool) ($data['panel'] ?? $destination->panel);
        if ($panel !== $destination->panel && ! Edition::installAdmin($user, $workspace)) {
            throw ValidationException::withMessages(['panel' => __('Only whoever runs this panel can send its own traces and logs.')]);
        }

        $destination->forceFill([
            'user_id' => $user->id,
            'name' => filled($data['name'] ?? null) ? trim((string) $data['name']) : PinnedAddress::host($endpoint),
            'endpoint' => $endpoint,
            'headers' => $headers === [] ? null : $headers,
            'traces' => $data['traces'],
            'metrics' => $data['metrics'],
            'logs' => $data['logs'],
            'panel' => $panel,
            'applies_to' => $this->rules($workspace, $data['rules']) ?: null,
            'status' => null,
        ]);
        $destination->setRelation('workspace', $workspace);
        try {
            $sender->test($destination);
        } catch (IntegrationFailed $e) {
            throw ValidationException::withMessages([$e->field ?? 'endpoint' => $e->formMessage(PinnedAddress::host($endpoint))]);
        }
        $destination->save();
        PanelEvents::changed();
        app(Collectors::class)->sync($workspace);
    }

    /**
     * @param  list<array{field: string, value: mixed}>  $given
     * @return list<array{field: string, value: string}>
     */
    private function rules(Workspace $workspace, array $given): array
    {
        $given = array_map(fn (array $rule) => ['field' => $rule['field'], 'value' => (string) $rule['value']], $given);
        $machines = array_values(array_filter($given, fn (array $rule) => $rule['field'] === 'machine'));
        $known = $workspace->machines()->whereKey(array_map(fn (array $rule) => (int) $rule['value'], $machines))->pluck('id')->all();
        if (count($known) !== count(array_unique(array_column($machines, 'value')))) {
            throw ValidationException::withMessages(['rules' => __('One of those machines isn’t in this workspace.')]);
        }

        return [
            ...array_map(fn (int $id) => ['field' => 'machine', 'value' => (string) $id], array_values($known)),
            ...MachinePolicies::rules($workspace, array_values(array_filter($given, fn (array $rule) => $rule['field'] !== 'machine')), 'rules'),
        ];
    }

    /**
     * @param  iterable<Machine>  $machines
     * @param  iterable<Tag>  $tags
     * @return array<string, mixed>
     */
    private function destination(OtelDestination $destination, iterable $machines, iterable $tags): array
    {
        $tags = collect($tags)->keyBy('id');
        $names = collect($machines)->keyBy('id');

        return [
            'id' => $destination->id,
            'name' => $destination->name,
            'endpoint' => $destination->endpoint,
            'headers' => array_keys($destination->headers ?? []),
            'traces' => $destination->traces,
            'metrics' => $destination->metrics,
            'logs' => $destination->logs,
            'panel' => $destination->panel,
            'paused' => $destination->paused,
            'rules' => array_map(fn (array $rule) => [...$rule, 'label' => match ($rule['field']) {
                'machine' => $names->get((int) $rule['value'])->name ?? __('A removed machine'),
                'tag' => $tags->get((int) $rule['value'])->name ?? __('A removed tag'),
                default => $rule['value'],
            }], $destination->applies_to ?? []),
            'machineCount' => collect($machines)->filter(fn (Machine $machine) => $destination->covers($machine))->count(),
            'signals' => collect(OtelDestination::SIGNALS)->filter(fn (string $signal) => $destination->getAttribute($signal))
                ->mapWithKeys(fn (string $signal) => [$signal => collect($destination->signal($signal))->only(['at', 'count', 'error'])->all()])->all(),
        ];
    }

    /**
     * @param  iterable<OtelDestination>  $destinations
     * @return array{state: string, tracer: bool, error: string|null, seenAt: string|null, traceAt: string|null, jobId: string|null, failing: list<string>}|null
     */
    private function collector(?OtelCollector $collector, iterable $destinations, Machine $machine): ?array
    {
        if ($collector === null) {
            return null;
        }
        $job = $collector->job;
        $failing = [];
        foreach ($destinations as $destination) {
            $delivery = $collector->delivery[$destination->id] ?? null;
            if ($delivery !== null && ! $destination->paused && $delivery['failedAt'] !== null && ($delivery['sentAt'] === null || $delivery['failedAt'] > $delivery['sentAt'])) {
                $failing[] = $destination->name;
            }
        }

        return [
            'state' => match (true) {
                $job?->isActive() === true && ! $job->isStale() => 'installing',
                $collector->error !== null => 'failed',
                $collector->seen_at === null => $job?->finished_at?->lt(now()->subMinutes(4)) === true ? 'silent' : 'installing',
                // It reports every minute, traffic or not.
                $collector->seen_at->lt(now()->subMinutes(5)) => $machine->isOnline() ? 'silent' : 'offline',
                default => 'on',
            },
            'tracer' => $collector->tracer,
            'error' => $collector->error,
            'seenAt' => $collector->seen_at?->toIso8601String(),
            'traceAt' => $collector->trace_at?->toIso8601String(),
            'jobId' => $collector->job_id,
            'failing' => $failing,
        ];
    }
}
