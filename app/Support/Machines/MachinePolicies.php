<?php

namespace App\Support\Machines;

use App\Jobs\ApplyMachinePolicy;
use App\Models\Machine;
use App\Models\MachinePolicy;
use App\Models\Workspace;
use App\Support\DaemonGatewayClient;
use App\Support\Tags\Tags;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class MachinePolicies
{
    public const string KEEPS_DOCKER = 'This machine’s policy keeps its Docker images, so clean-up is off.';

    /** @var array<int, true>|null machines whose policy changed, while a change is being made */
    private static ?array $changed = null;

    public static function defaultFor(Workspace $workspace): MachinePolicy
    {
        $policy = $workspace->machinePolicies()->where('is_default', true)->orderBy('id')->first();
        if ($policy !== null) {
            return $policy;
        }

        return DB::transaction(function () use ($workspace) {
            Workspace::query()->whereKey($workspace->id)->lockForUpdate()->first();

            return $workspace->machinePolicies()->where('is_default', true)->first()
                ?? $workspace->machinePolicies()->create(['name' => __('Default'), 'is_default' => true, ...MachinePolicy::preset(null)]);
        });
    }

    public static function for(Machine $machine): MachinePolicy
    {
        return self::resolve($machine)['policy'];
    }

    /**
     * A machine follows the policy it picked itself, else the first policy
     * (by position) whose rules match it, else the workspace's default.
     *
     * @param  Collection<int, MachinePolicy>|null  $ruled
     * @return array{policy: MachinePolicy, from: 'machine'|'rule'|'default'}
     */
    public static function resolve(Machine $machine, ?Collection $ruled = null, ?MachinePolicy $default = null): array
    {
        if ($machine->machine_policy_id !== null && ($own = $machine->policy) !== null) {
            return ['policy' => $own, 'from' => 'machine'];
        }

        foreach ($ruled ?? self::ruled($machine->workspace_id) as $policy) {
            if ($policy->appliesTo($machine)) {
                return ['policy' => $policy, 'from' => 'rule'];
            }
        }

        return ['policy' => $default ?? self::defaultFor($machine->workspace), 'from' => 'default'];
    }

    /** @return Collection<int, MachinePolicy> */
    public static function ruled(int $workspaceId): Collection
    {
        return MachinePolicy::query()->where('workspace_id', $workspaceId)->whereNotNull('applies_to')->orderBy('position')->orderBy('id')->get()
            ->filter(fn (MachinePolicy $policy) => ($policy->applies_to ?? []) !== [])->values();
    }

    /**
     * Cleans the rules a policy applies by. A tag rule may name its tag by id
     * or name; it's kept by id so renaming the tag doesn't break it.
     *
     * @param  list<array{field: string, value: string}>  $given
     * @return list<array{field: string, value: string}>
     */
    public static function rules(Workspace $workspace, array $given, string $errorKey = 'appliesTo'): array
    {
        $rules = [];
        foreach ($given as $rule) {
            $field = (string) $rule['field'];
            $value = trim((string) $rule['value']);
            if ($field === 'tag') {
                $tag = Tags::find($workspace, $value);
                if ($tag === null) {
                    throw ValidationException::withMessages([$errorKey => __('There’s no tag “:name” here.', ['name' => $value])]);
                }
                $value = (string) $tag->id;
            }
            $rules[$field.'='.mb_strtolower($value)] = ['field' => $field, 'value' => $value];
        }

        return array_values($rules);
    }

    /**
     * A rule as people read it: a tag rule names its tag.
     *
     * @param  array{field: string, value: string}|null  $rule
     * @return array{field: string, value: string}|null
     */
    public static function describeRule(Workspace $workspace, ?array $rule): ?array
    {
        if ($rule === null || $rule['field'] !== 'tag') {
            return $rule;
        }

        return ['field' => 'tag', 'value' => $workspace->tags()->whereKey((int) $rule['value'])->value('name') ?? $rule['value']];
    }

    /** @return Builder<Machine> */
    public static function following(MachinePolicy $policy): Builder
    {
        $workspace = $policy->workspace;
        $ids = array_keys(array_filter(self::effective($workspace, null), fn (int $id) => $id === $policy->id));

        return Machine::query()->where('workspace_id', $policy->workspace_id)->whereIn('id', $ids);
    }

    /** @return array<string, bool|string> */
    public static function enrolSettings(Machine $machine): array
    {
        return self::for($machine)->toDaemon();
    }

    /** @param  iterable<Machine|int>  $machines */
    public static function push(iterable $machines): void
    {
        foreach ($machines as $machine) {
            ApplyMachinePolicy::dispatch($machine instanceof Machine ? $machine->id : (int) $machine)->afterCommit();
        }
    }

    /**
     * @template T
     *
     * @param  iterable<int>  $machineIds
     * @param  callable(): T  $change
     * @return T
     */
    public static function whileChanging(Workspace $workspace, iterable $machineIds, callable $change): mixed
    {
        $ids = array_values(collect($machineIds)->map(fn ($id) => (int) $id)->unique()->all());
        // A change made inside another (tags saved with a machine's details)
        // leaves the sending to the outer one, so a machine gets its policy once.
        $outer = self::$changed === null;
        self::$changed ??= [];
        try {
            $before = self::effective($workspace, $ids);
            $result = $change();
            $after = self::effective($workspace, $ids);
            self::$changed += array_fill_keys(array_keys(array_diff_assoc($after, $before)), true);
            $changed = self::$changed;
        } finally {
            if ($outer) {
                self::$changed = null;
            }
        }
        if ($outer) {
            self::push(array_keys($changed));
        }

        return $result;
    }

    /**
     * @param  list<int>|null  $ids
     * @return array<int, int>
     */
    public static function effective(Workspace $workspace, ?array $ids = null): array
    {
        if ($ids === []) {
            return [];
        }
        $ruled = self::ruled($workspace->id);
        $default = self::defaultFor($workspace);

        return $workspace->machines()->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))
            ->with(['policy', 'tags'])->get()
            ->mapWithKeys(fn (Machine $machine) => [$machine->id => self::resolve($machine, $ruled, $default)['policy']->id])
            ->all();
    }

    /** @param  array<string, mixed>|null  $reported */
    public static function sync(Machine $machine, ?array $reported = null): bool
    {
        $policy = self::for($machine);
        $wanted = $policy->toDaemon();
        if ($reported !== null) {
            $wanted = array_filter($wanted, fn ($value, $key) => array_key_exists($key, $reported) && $reported[$key] !== $value, ARRAY_FILTER_USE_BOTH);
        }

        $machine->forceFill(['log_ip_masking' => $policy->log_ip_masking]);

        if ($wanted === []) {
            $machine->forceFill(['policy_pending' => false])->save();

            return true;
        }

        try {
            if ($machine->uid === null) {
                throw new RuntimeException('Not connected yet.');
            }
            app(DaemonGatewayClient::class)->control($machine, ['type' => 'reconfigure', ...$wanted]);
            $machine->forceFill(['policy_pending' => false])->save();

            return true;
        } catch (RuntimeException) {
            $machine->forceFill(['policy_pending' => true])->save();

            return false;
        }
    }
}
