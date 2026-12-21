<?php

namespace App\Http\Controllers;

use App\Jobs\ClearMachineData;
use App\Models\Activity;
use App\Models\DaemonRelease;
use App\Models\Machine;
use App\Models\MachinePolicy;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\DaemonJobQueue;
use App\Support\DaemonUpdates;
use App\Support\Machines\MachineDataEraser;
use App\Support\Machines\MachineMetadata;
use App\Support\Machines\MachinePolicies;
use App\Support\Machines\UpdateRestarts;
use App\Support\Tags\Tags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

class WorkspaceMachinePolicyController extends Controller
{
    public function show(Workspace $workspace): Response
    {
        $default = MachinePolicies::defaultFor($workspace);
        $policies = $workspace->machinePolicies()->orderByDesc('is_default')->orderBy('position')->orderBy('id')->get();
        $assigned = MachinePolicies::effective($workspace);
        $machines = $workspace->machines()->get(['id', 'name', 'daemon_version', 'policy_pending', 'facts', 'workspace_id', 'machine_policy_id'])->keyBy('id');

        return Inertia::render('workspace/settings/MachinePolicies', [
            'workspace' => $workspace->toPageProps(),
            'canManage' => Gate::allows('manageMachines', $workspace),
            'defaultPolicyId' => $default->id,
            'policies' => $policies->map(function (MachinePolicy $policy) use ($assigned, $machines) {
                $following = $machines->only(array_keys(array_filter($assigned, fn (int $id) => $id === $policy->id)));
                $behind = $policy->updates === 'automatic' ? collect() : $following->filter(fn (Machine $machine) => DaemonUpdates::available($machine) !== null);

                return [
                    ...$policy->toPageProps(),
                    'machines' => $following->count(),
                    'pending' => $following->where('policy_pending', true)->count(),
                    'outdated' => $following->reject(fn (Machine $machine) => DaemonJobQueue::canFollowPolicy($machine))->pluck('name')->values(),
                    'updatable' => $behind->count(),
                ];
            })->values(),
            'metadata' => MachineMetadata::inUse($workspace),
            'tags' => Tags::forPage($workspace),
            'releases' => DaemonRelease::query()->where('channel', 'stable')->get(['version'])->pluck('version')->unique()
                ->sort(fn (string $a, string $b) => DaemonRelease::compare($b, $a))->values()->take(20),
            'since' => 'v'.config('daemon.policy_since'),
        ]);
    }

    #[Audited]
    public function store(Request $request, Workspace $workspace): RedirectResponse
    {
        Gate::authorize('manageMachines', $workspace);
        $data = $this->validated($request, $workspace);

        $policy = MachinePolicies::whileChanging($workspace, $workspace->machines()->pluck('id'),
            fn () => $workspace->machinePolicies()->create([...$data['settings'], 'name' => $data['name'], 'position' => (int) $workspace->machinePolicies()->max('position') + 1]));
        Activity::record($workspace, 'machine_policy.create', $policy->name);

        return back();
    }

    #[Audited]
    public function update(Request $request, Workspace $workspace, MachinePolicy $policy): RedirectResponse
    {
        abort_unless($policy->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        $data = $this->validated($request, $workspace, $policy);

        $policy->fill([...$data['settings'], 'name' => $data['name']]);
        if (! $policy->isDirty()) {
            AuditContext::nothingChanged();

            return back();
        }
        $narrowed = ($policy->isDirty('logs') && ! $policy->logs)
            || ($policy->logs && $policy->isDirty('log_ip_masking') && $policy->getOriginal('log_ip_masking') === 'off');
        $settingsChanged = $policy->isDirty(['discovery', 'logs', 'log_ip_masking', 'security_watch', 'error_reports', 'updates', 'pinned_version']);

        MachinePolicies::whileChanging($workspace, $workspace->machines()->pluck('id'), fn () => $policy->save());
        $machines = MachinePolicies::following($policy)->pluck('id');
        if ($settingsChanged) {
            MachinePolicies::push($machines);
        }
        Activity::record($workspace, 'machine_policy.update', $policy->name, meta: ['machines' => $machines->count()]);

        if ($narrowed && $data['clear_logs']) {
            foreach ($machines as $id) {
                ClearMachineData::dispatch($id, MachineDataEraser::forFeature('logs'), $request->user()->id, rescan: false)->afterCommit();
            }
        }

        return back();
    }

    /** Which policy a machine that more than one matches follows: the first in this order. */
    #[Audited]
    public function reorder(Request $request, Workspace $workspace): RedirectResponse
    {
        Gate::authorize('manageMachines', $workspace);
        $data = $request->validate([
            'policies' => ['required', 'array', 'max:200'],
            'policies.*' => ['integer', Rule::exists('machine_policies', 'id')->where('workspace_id', $workspace->id)],
        ]);
        $given = array_values(array_unique(array_map('intval', $data['policies'])));
        $rest = $workspace->machinePolicies()->whereNotIn('id', $given)->orderBy('position')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $order = [...$given, ...$rest];
        $before = $workspace->machinePolicies()->orderBy('position')->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        if ($before === $order) {
            AuditContext::nothingChanged();

            return back();
        }

        MachinePolicies::whileChanging($workspace, $workspace->machines()->pluck('id'), fn () => DB::transaction(function () use ($workspace, $order) {
            foreach ($order as $position => $id) {
                $workspace->machinePolicies()->whereKey($id)->update(['position' => $position + 1]);
            }
        }));
        Activity::record($workspace, 'machine_policy.reorder', null);

        return back();
    }

    #[Audited]
    public function makeDefault(Workspace $workspace, MachinePolicy $policy): RedirectResponse
    {
        abort_unless($policy->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        if ($policy->is_default) {
            AuditContext::nothingChanged();

            return back();
        }

        MachinePolicies::whileChanging($workspace, $workspace->machines()->pluck('id'), fn () => DB::transaction(function () use ($workspace, $policy) {
            $workspace->machinePolicies()->where('is_default', true)->update(['is_default' => false]);
            $policy->forceFill(['is_default' => true, 'applies_to' => null])->save();
        }));
        Activity::record($workspace, 'machine_policy.default', $policy->name);

        return back();
    }

    #[Audited]
    public function destroy(Workspace $workspace, MachinePolicy $policy): RedirectResponse
    {
        abort_unless($policy->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        if ($policy->is_default) {
            return back()->withErrors(['policy' => __('Make another policy the default first.')]);
        }

        MachinePolicies::whileChanging($workspace, $workspace->machines()->pluck('id'), fn () => $policy->delete());
        Activity::record($workspace, 'machine_policy.delete', $policy->name);

        return back();
    }

    #[Audited]
    public function installUpdates(Workspace $workspace, MachinePolicy $policy, DaemonUpdates $updates): RedirectResponse
    {
        abort_unless($policy->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);

        [$sent, $missed] = [0, []];
        foreach (MachinePolicies::following($policy)->get() as $machine) {
            if (DaemonUpdates::available($machine) === null) {
                continue;
            }
            try {
                $release = $updates->install($machine);
                Activity::record($workspace, 'machine.daemon_update', $machine->name, $machine, meta: ['from' => $machine->daemon_version, 'to' => $release->version]);
                $sent++;
            } catch (RuntimeException) {
                $missed[] = $machine->name;
            }
        }
        if ($sent === 0 && $missed === []) {
            throw ValidationException::withMessages(['update' => __('Every machine that follows it is up to date.')]);
        }
        Inertia::flash('toast', ['type' => $missed === [] ? 'success' : 'warning', 'message' => $missed === []
            ? trans_choice('{1} Updating 1 machine. It reconnects by itself in a minute or so.|[2,*] Updating :count machines. They reconnect by themselves in a minute or so.', $sent, ['count' => $sent])
            : __('Updating :sent. Couldn’t reach :names: try again once they’re online.', ['sent' => $sent, 'names' => implode(', ', $missed)])]);

        return back();
    }

    /**
     * @return array{name: string, settings: array<string, mixed>, clear_logs: bool}
     */
    private function validated(Request $request, Workspace $workspace, ?MachinePolicy $policy = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', Rule::unique('machine_policies', 'name')->where('workspace_id', $workspace->id)->ignore($policy?->id)],
            'discovery' => ['required', 'boolean'],
            'logs' => ['required', 'boolean'],
            'log_ip_masking' => ['required', Rule::in(MachinePolicy::MASKING)],
            'security_watch' => ['required', 'boolean'],
            'error_reports' => ['sometimes', 'boolean'],
            'status_page_new' => ['required', 'boolean'],
            'docker_cleanup' => ['sometimes', 'boolean'],
            'updates' => ['required', Rule::in(MachinePolicy::UPDATES)],
            'pinned_version' => ['nullable', 'required_if:updates,pinned', 'string', Rule::exists('daemon_releases', 'version')->where('channel', 'stable')],
            'applies_to' => ['sometimes', 'nullable', 'array', 'max:20'],
            'applies_to.*.field' => ['required', 'string', 'max:50', fn ($attribute, $value, $fail) => MachineMetadata::validField((string) $value) || $fail(__('Pick provider, region, tier or a tag.'))],
            'applies_to.*.value' => ['required', 'string', 'max:'.MachineMetadata::MAX_VALUE],
            'clear_logs' => ['sometimes', 'boolean'],
            ...UpdateRestarts::rules('protected_services'),
        ], [
            'name.unique' => __('There’s already a policy with that name.'),
            'pinned_version.required_if' => __('Pick the version to stay on.'),
            'pinned_version.exists' => __('That isn’t a released version.'),
        ]);

        /** @var list<array{field: string, value: string}> $given */
        $given = $data['applies_to'] ?? [];
        $rules = MachinePolicies::rules($workspace, $given, 'applies_to');

        return [
            'name' => trim($data['name']),
            'settings' => [
                'discovery' => (bool) $data['discovery'],
                'logs' => (bool) $data['logs'],
                'log_ip_masking' => $data['log_ip_masking'],
                'security_watch' => (bool) $data['security_watch'],
                'error_reports' => (bool) ($data['error_reports'] ?? $policy->error_reports ?? true),
                'status_page_new' => (bool) $data['status_page_new'],
                'docker_cleanup' => (bool) ($data['docker_cleanup'] ?? $policy->docker_cleanup ?? true),
                'updates' => $data['updates'],
                'pinned_version' => $data['updates'] === 'pinned' ? $data['pinned_version'] : null,
                'applies_to' => ($policy->is_default ?? false) || $rules === [] ? null : $rules,
                'protected_services' => array_key_exists('protected_services', $data)
                    ? (UpdateRestarts::clean($data['protected_services'] ?? []) ?: null)
                    : ($policy?->protected_services ?: null),
            ],
            'clear_logs' => (bool) ($data['clear_logs'] ?? false),
        ];
    }
}
