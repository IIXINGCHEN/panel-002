<?php

namespace App\Support\Tags;

use App\Models\DaemonEnrolment;
use App\Models\Machine;
use App\Models\MachinePolicy;
use App\Models\OtelDestination;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Workspace;
use App\Models\WorkspaceStatusPage;
use App\Support\Machines\MachinePolicies;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Workspace tags: what they're called, which machines and projects carry
 * them, and what else points at them (policy rules, status pages, join
 * commands that haven't been used yet).
 */
final class Tags
{
    /** @var list<string> */
    public const COLORS = ['gray', 'red', 'orange', 'amber', 'green', 'teal', 'blue', 'indigo', 'purple', 'pink'];

    /** @var array<string, class-string<Machine|Project>> */
    public const TYPES = ['machine' => Machine::class, 'project' => Project::class];

    public const MAX_NAME = 100;

    public const MAX_DESCRIPTION = 200;

    public const MAX_PER_RESOURCE = 30;

    public static function clean(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
    }

    public static function key(string $name): string
    {
        return mb_strtolower(self::clean($name));
    }

    /** "team" for "team:infra"; null when there's nothing on one side of the colon. */
    public static function scopeOf(string $name): ?string
    {
        $at = mb_strpos($name, ':');
        if ($at === false) {
            return null;
        }
        $scope = trim(mb_substr($name, 0, $at));
        $value = trim(mb_substr($name, $at + 1));

        return $scope === '' || $value === '' ? null : $scope;
    }

    public static function colorFor(string $name): string
    {
        return self::COLORS[abs(crc32(self::key($name))) % count(self::COLORS)];
    }

    public static function validName(string $name, string $errorKey = 'name'): string
    {
        $name = self::clean($name);
        if ($name === '') {
            throw ValidationException::withMessages([$errorKey => __('Give the tag a name.')]);
        }
        if (mb_strlen($name) > self::MAX_NAME) {
            throw ValidationException::withMessages([$errorKey => __('Tag names can be up to :max characters.', ['max' => self::MAX_NAME])]);
        }
        if (preg_match('/[\p{Cc},]/u', $name) === 1) {
            throw ValidationException::withMessages([$errorKey => __('Tag names can’t have commas or control characters.')]);
        }

        return $name;
    }

    public static function create(Workspace $workspace, string $name, ?string $color = null, ?string $description = null, string $errorKey = 'name'): Tag
    {
        $name = self::validName($name, $errorKey);
        if ($workspace->tags()->where('key', self::key($name))->exists()) {
            throw ValidationException::withMessages([$errorKey => __('There’s already a tag called “:name”.', ['name' => $name])]);
        }

        return $workspace->tags()->create([
            'name' => $name,
            'key' => self::key($name),
            'color' => in_array($color, self::COLORS, true) ? $color : self::colorFor($name),
            'description' => self::description($description),
        ]);
    }

    public static function findOrCreate(Workspace $workspace, string $name, string $errorKey = 'tags'): Tag
    {
        $name = self::validName($name, $errorKey);

        return $workspace->tags()->where('key', self::key($name))->first()
            ?? self::create($workspace, $name, errorKey: $errorKey);
    }

    /** A tag by its id or its name (any case). */
    public static function find(Workspace $workspace, int|string $reference): ?Tag
    {
        if (is_int($reference) || ctype_digit($reference)) {
            $byId = $workspace->tags()->whereKey((int) $reference)->first();
            if ($byId !== null || is_int($reference)) {
                return $byId;
            }
        }

        return $workspace->tags()->where('key', self::key($reference))->first();
    }

    /**
     * Tags by id or name. Names that aren't tags yet are made when $create,
     * else they're an error.
     *
     * @param  iterable<mixed>  $references
     * @return Collection<int, Tag>
     */
    public static function resolve(Workspace $workspace, iterable $references, bool $create = false, string $errorKey = 'tags'): Collection
    {
        $references = is_array($references) ? $references : iterator_to_array($references, false);
        if ($create) {
            // Checked before any new tag is made, so a refused change leaves none behind.
            self::oneEachScope(collect($references)->map(fn ($reference) => match (true) {
                $reference instanceof Tag => $reference->name,
                is_int($reference), is_string($reference) => self::find($workspace, $reference)->name ?? (is_string($reference) ? self::clean($reference) : null),
                default => null,
            })->filter()->unique(fn (string $name) => self::key($name)), $errorKey);
        }
        $tags = collect();
        foreach ($references as $reference) {
            if ($reference instanceof Tag) {
                $tag = $reference->workspace_id === $workspace->id ? $reference : null;
            } elseif (is_int($reference) || is_string($reference)) {
                $tag = self::find($workspace, $reference);
                if ($tag === null && $create && is_string($reference) && ! ctype_digit($reference)) {
                    $tag = self::findOrCreate($workspace, $reference, $errorKey);
                }
            } else {
                $tag = null;
            }
            if ($tag === null) {
                throw ValidationException::withMessages([$errorKey => __('There’s no tag “:name” here.', ['name' => is_scalar($reference) ? (string) $reference : '?'])]);
            }
            $tags->put($tag->id, $tag);
        }

        return $tags->values();
    }

    /**
     * Changes the tags on some machines or projects. $set replaces what each
     * has; $add and $remove change it a few at a time. A tag added in a
     * scope ("team:…") takes the place of the one in that scope already.
     *
     * @param  'machine'|'project'  $type
     * @param  iterable<int>  $ids
     * @param  Collection<int, Tag>|null  $set
     * @param  Collection<int, Tag>  $add
     * @param  Collection<int, Tag>  $remove
     * @return int how many of them changed
     */
    public static function change(Workspace $workspace, string $type, iterable $ids, ?Collection $set = null, ?Collection $add = null, ?Collection $remove = null, string $errorKey = 'tags'): int
    {
        $ids = array_values(collect($ids)->map(fn ($id) => (int) $id)->unique()->all());
        $add ??= collect();
        $remove ??= collect();
        if ($set !== null) {
            self::oneEachScope($set, $errorKey);
        }
        self::oneEachScope($add, $errorKey);

        $apply = function () use ($workspace, $type, $ids, $set, $add, $remove, $errorKey): int {
            return DB::transaction(function () use ($workspace, $type, $ids, $set, $add, $remove, $errorKey): int {
                $changed = 0;
                foreach (self::models($workspace, $type, $ids) as $model) {
                    /** @var Machine|Project $model */
                    $before = $model->tags;
                    $after = ($set ?? $before)->keyBy('id');
                    foreach ($remove as $tag) {
                        $after->forget($tag->id);
                    }
                    foreach ($add as $tag) {
                        $scope = $tag->scope();
                        if ($scope !== null) {
                            $after = $after->reject(fn (Tag $other) => $other->id !== $tag->id && $other->scope() !== null && mb_strtolower((string) $other->scope()) === mb_strtolower($scope));
                        }
                        $after->put($tag->id, $tag);
                    }
                    if ($after->count() > self::MAX_PER_RESOURCE) {
                        throw ValidationException::withMessages([$errorKey => __('Something can have up to :max tags.', ['max' => self::MAX_PER_RESOURCE])]);
                    }
                    $wanted = $after->keys()->map(fn ($id) => (int) $id)->sort()->values()->all();
                    $had = $before->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
                    if ($wanted !== $had) {
                        $model->tags()->sync($wanted);
                        $model->unsetRelation('tags');
                        $changed++;
                    }
                }

                return $changed;
            });
        };

        return $type === 'machine' ? MachinePolicies::whileChanging($workspace, $ids, $apply) : $apply();
    }

    /**
     * @param  array{name?: string, color?: string, description?: string|null}  $changes
     * @return list<string> what changed
     */
    public static function update(Tag $tag, array $changes): array
    {
        $fields = [];
        if (array_key_exists('name', $changes)) {
            $name = self::validName((string) $changes['name']);
            $clash = Tag::query()->where('workspace_id', $tag->workspace_id)->where('key', self::key($name))->whereKeyNot($tag->id)->exists();
            if ($clash) {
                throw ValidationException::withMessages(['name' => __('There’s already a tag called “:name”. Merge them instead.', ['name' => $name])]);
            }
            self::scopeFree($tag, self::scopeOf($name), [$tag->id], 'name');
            $tag->forceFill(['name' => $name, 'key' => self::key($name)]);
        }
        if (array_key_exists('color', $changes) && in_array($changes['color'], self::COLORS, true)) {
            $tag->forceFill(['color' => $changes['color']]);
        }
        if (array_key_exists('description', $changes)) {
            $tag->forceFill(['description' => self::description($changes['description'])]);
        }
        foreach (['name', 'color', 'description'] as $field) {
            if ($tag->isDirty($field)) {
                $fields[] = $field;
            }
        }
        $tag->save();

        return $fields;
    }

    /** Puts everything tagged $from under $into, then deletes $from. */
    public static function merge(Tag $from, Tag $into): void
    {
        if ($from->id === $into->id || $from->workspace_id !== $into->workspace_id) {
            throw ValidationException::withMessages(['into' => __('Pick another tag in this workspace.')]);
        }
        $workspace = $from->workspace;
        // Repointed rules change the policy of machines that only had $into, too.
        $machines = DB::table('taggables')->whereIn('tag_id', [$from->id, $into->id])->where('taggable_type', 'machine')
            ->pluck('taggable_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        MachinePolicies::whileChanging($workspace, $machines, fn () => DB::transaction(function () use ($from, $into) {
            // Like adding a scoped tag: $into takes the place of the one in its scope.
            $sameScope = $into->scope() === null ? [] : Tag::query()->where('workspace_id', $into->workspace_id)
                ->whereKeyNot([$from->id, $into->id])->get()
                ->filter(fn (Tag $tag) => $tag->scope() !== null && mb_strtolower((string) $tag->scope()) === mb_strtolower((string) $into->scope()))
                ->pluck('id')->all();
            foreach (DB::table('taggables')->where('tag_id', $from->id)->get() as $row) {
                if ($sameScope !== []) {
                    DB::table('taggables')->whereIn('tag_id', $sameScope)
                        ->where('taggable_type', $row->taggable_type)->where('taggable_id', $row->taggable_id)->delete();
                }
                DB::table('taggables')->insertOrIgnore(['tag_id' => $into->id, 'taggable_type' => $row->taggable_type, 'taggable_id' => $row->taggable_id]);
            }
            self::repoint($from, $into);
            $from->delete();
        }));
    }

    public static function delete(Tag $tag): void
    {
        $workspace = $tag->workspace;
        $machines = $tag->machines()->pluck('machines.id')->map(fn ($id) => (int) $id)->all();

        MachinePolicies::whileChanging($workspace, $machines, fn () => DB::transaction(function () use ($tag) {
            self::repoint($tag, null);
            $tag->delete();
        }));
    }

    /**
     * How many machines and projects carry each of the workspace's tags.
     *
     * @return array<int, array{machines: int, projects: int}>
     */
    public static function usage(Workspace $workspace): array
    {
        $counts = [];
        $rows = DB::table('taggables')->join('tags', 'tags.id', '=', 'taggables.tag_id')
            ->where('tags.workspace_id', $workspace->id)
            ->groupBy('taggables.tag_id', 'taggables.taggable_type')
            ->selectRaw('taggables.tag_id as tag, taggables.taggable_type as type, count(*) as total')
            ->get();
        foreach ($rows as $row) {
            $counts[(int) $row->tag] ??= ['machines' => 0, 'projects' => 0];
            $key = $row->type === 'machine' ? 'machines' : 'projects';
            $counts[(int) $row->tag][$key] = (int) $row->total;
        }

        return $counts;
    }

    /** @return list<array{id: int, name: string, color: string, description: string|null, scope: string|null}> */
    public static function forPage(Workspace $workspace): array
    {
        return array_values($workspace->tags()->get()->map(fn (Tag $tag) => $tag->toPageProps())->all());
    }

    /**
     * @param  'machine'|'project'  $type
     * @param  list<int>  $ids
     * @return EloquentCollection<int, Machine>|EloquentCollection<int, Project>
     */
    private static function models(Workspace $workspace, string $type, array $ids): EloquentCollection
    {
        $query = $type === 'machine' ? $workspace->machines() : $workspace->projects();

        return $query->whereIn('id', $ids)->with('tags')->lockForUpdate()->get();
    }

    /** @param  iterable<Tag|string>  $tags  tags, or tag names */
    private static function oneEachScope(iterable $tags, string $errorKey): void
    {
        $seen = [];
        foreach ($tags as $tag) {
            $name = $tag instanceof Tag ? $tag->name : $tag;
            $scope = self::scopeOf($name);
            if ($scope === null) {
                continue;
            }
            $scope = mb_strtolower($scope);
            if (isset($seen[$scope])) {
                throw ValidationException::withMessages([$errorKey => __('“:first” and “:second” are both :scope tags. Something can have one of them.', ['first' => $seen[$scope], 'second' => $name, 'scope' => $scope])]);
            }
            $seen[$scope] = $name;
        }
    }

    /**
     * Refuses a rename into $scope when something with $tag also has another
     * tag in that scope.
     *
     * @param  list<int>  $ignore
     */
    private static function scopeFree(Tag $tag, ?string $scope, array $ignore, string $errorKey): void
    {
        if ($scope === null || mb_strtolower((string) $tag->scope()) === mb_strtolower($scope)) {
            return;
        }
        $siblings = Tag::query()->where('workspace_id', $tag->workspace_id)->whereKeyNot($ignore)->get()
            ->filter(fn (Tag $other) => $other->scope() !== null && mb_strtolower((string) $other->scope()) === mb_strtolower($scope));
        if ($siblings->isEmpty()) {
            return;
        }
        $mine = DB::table('taggables')->where('tag_id', $tag->id)->get(['taggable_type', 'taggable_id']);
        foreach ($mine as $row) {
            $clash = DB::table('taggables')->whereIn('tag_id', $siblings->pluck('id'))
                ->where('taggable_type', $row->taggable_type)->where('taggable_id', $row->taggable_id)->value('tag_id');
            if ($clash !== null) {
                throw ValidationException::withMessages([$errorKey => __('Something with this tag already has :other, and can have one :scope tag. Merge them instead.', ['other' => (string) $siblings->firstWhere('id', $clash)?->name, 'scope' => $scope])]);
            }
        }
    }

    /** Policy rules, status pages and join commands that point at $from now point at $into, or at nothing. */
    private static function repoint(Tag $from, ?Tag $into): void
    {
        $workspaceId = $from->workspace_id;

        foreach (MachinePolicy::query()->where('workspace_id', $workspaceId)->whereNotNull('applies_to')->get() as $policy) {
            $rules = $policy->applies_to ?? [];
            $next = [];
            foreach ($rules as $rule) {
                if ($rule['field'] === 'tag' && (int) $rule['value'] === $from->id) {
                    if ($into === null) {
                        continue;
                    }
                    $rule = ['field' => 'tag', 'value' => (string) $into->id];
                }
                if (! in_array($rule, $next, true)) {
                    $next[] = $rule;
                }
            }
            if ($next !== $rules) {
                $policy->forceFill(['applies_to' => $next === [] ? null : $next])->save();
            }
        }

        // A removed tag stays in a telemetry destination's rules: with none left it would send from every machine.
        foreach ($into === null ? [] : OtelDestination::query()->where('workspace_id', $workspaceId)->whereNotNull('applies_to')->get() as $destination) {
            $rules = $destination->applies_to ?? [];
            $next = [];
            foreach ($rules as $rule) {
                if ($rule['field'] === 'tag' && (int) $rule['value'] === $from->id) {
                    $rule = ['field' => 'tag', 'value' => (string) $into->id];
                }
                if (! in_array($rule, $next, true)) {
                    $next[] = $rule;
                }
            }
            if ($next !== $rules) {
                $destination->forceFill(['applies_to' => $next])->save();
            }
        }

        foreach (WorkspaceStatusPage::query()->where('workspace_id', $workspaceId)->whereNotNull('tags')->get() as $page) {
            $ids = $page->tags ?? [];
            if (! in_array($from->id, $ids, true)) {
                continue;
            }
            $ids = array_values(array_unique(array_filter(array_map(fn (int $id) => $id === $from->id ? $into?->id : $id, $ids))));
            $page->forceFill(['tags' => $ids === [] ? null : $ids])->save();
        }

        foreach (DaemonEnrolment::query()->where('workspace_id', $workspaceId)->whereNull('used_at')->whereNotNull('metadata')->get() as $enrolment) {
            $metadata = $enrolment->metadata ?? [];
            $ids = $metadata['tags'] ?? [];
            if (! in_array($from->id, $ids, true)) {
                continue;
            }
            $metadata['tags'] = array_values(array_unique(array_filter(array_map(fn (int $id) => $id === $from->id ? $into?->id : $id, $ids))));
            $enrolment->forceFill(['metadata' => $metadata])->save();
        }
    }

    private static function description(mixed $description): ?string
    {
        $description = is_string($description) ? trim($description) : '';

        return $description === '' ? null : mb_substr($description, 0, self::MAX_DESCRIPTION);
    }

    /**
     * The tags on a model, for a page.
     *
     * @return list<array{id: int, name: string, color: string, description: string|null, scope: string|null}>
     */
    public static function of(Model $model): array
    {
        /** @var EloquentCollection<int, Tag> $tags */
        $tags = $model->getRelationValue('tags') ?? new EloquentCollection;

        return array_values($tags->map(fn (Tag $tag) => $tag->toPageProps())->all());
    }
}
