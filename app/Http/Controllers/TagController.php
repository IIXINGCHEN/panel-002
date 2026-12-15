<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\Tag;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Tags\Tags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class TagController extends Controller
{
    public function index(Workspace $workspace): Response
    {
        $usage = Tags::usage($workspace);

        return Inertia::render('workspace/settings/Tags', [
            'workspace' => $workspace->toPageProps(),
            'canManage' => Gate::allows('manageMachines', $workspace),
            'colors' => Tags::COLORS,
            'tags' => array_map(fn (array $tag) => [
                ...$tag,
                'machines' => $usage[$tag['id']]['machines'] ?? 0,
                'projects' => $usage[$tag['id']]['projects'] ?? 0,
            ], Tags::forPage($workspace)),
        ]);
    }

    #[Audited]
    public function store(Request $request, Workspace $workspace): RedirectResponse
    {
        Gate::authorize('manageMachines', $workspace);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:'.Tags::MAX_NAME],
            'color' => ['sometimes', 'nullable', Rule::in(Tags::COLORS)],
            'description' => ['sometimes', 'nullable', 'string', 'max:'.Tags::MAX_DESCRIPTION],
        ]);

        $tag = Tags::create($workspace, $data['name'], $data['color'] ?? null, $data['description'] ?? null);
        Activity::record($workspace, 'tag.create', $tag->name);

        return back();
    }

    #[Audited]
    public function update(Request $request, Workspace $workspace, Tag $tag): RedirectResponse
    {
        abort_unless($tag->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        $data = $request->validate([
            'name' => [Rule::excludeIf($request->input('name') === $tag->name), 'sometimes', 'required', 'string', 'max:'.Tags::MAX_NAME],
            'color' => ['sometimes', 'required', Rule::in(Tags::COLORS)],
            'description' => ['sometimes', 'nullable', 'string', 'max:'.Tags::MAX_DESCRIPTION],
        ]);

        $before = $tag->name;
        $fields = Tags::update($tag, $data);
        if ($fields === []) {
            AuditContext::nothingChanged();
        } else {
            Activity::record($workspace, 'tag.update', $tag->name, meta: array_filter([
                'from' => $before !== $tag->name ? $before : null,
                'fields' => implode(', ', $fields),
            ]));
        }

        return back();
    }

    #[Audited]
    public function merge(Request $request, Workspace $workspace, Tag $tag): RedirectResponse
    {
        abort_unless($tag->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);
        $data = $request->validate([
            'into' => ['required', 'integer', Rule::exists('tags', 'id')->where('workspace_id', $workspace->id)],
        ]);

        /** @var Tag $into */
        $into = $workspace->tags()->findOrFail((int) $data['into']);
        Tags::merge($tag, $into);
        Activity::record($workspace, 'tag.merge', $into->name, meta: ['from' => $tag->name]);

        return back();
    }

    #[Audited]
    public function destroy(Workspace $workspace, Tag $tag): RedirectResponse
    {
        abort_unless($tag->workspace_id === $workspace->id, 404);
        Gate::authorize('manageMachines', $workspace);

        Tags::delete($tag);
        Activity::record($workspace, 'tag.delete', $tag->name);

        return back();
    }

    /**
     * Tags some machines or projects. Names that aren't tags yet are made.
     * set replaces what each has; add and remove change it a few at a time.
     */
    #[Audited]
    public function assign(Request $request, Workspace $workspace): RedirectResponse
    {
        Gate::authorize('manageMachines', $workspace);
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(Tags::TYPES))],
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer'],
            'set' => ['sometimes', 'nullable', 'array', 'max:'.Tags::MAX_PER_RESOURCE],
            'set.*' => ['required'],
            'add' => ['sometimes', 'array', 'max:'.Tags::MAX_PER_RESOURCE],
            'add.*' => ['required'],
            'remove' => ['sometimes', 'array', 'max:100'],
            'remove.*' => ['required'],
        ]);

        /** @var 'machine'|'project' $type */
        $type = $data['type'];
        $ids = array_map('intval', $data['ids']);
        $owned = ($type === 'machine' ? $workspace->machines() : $workspace->projects())->whereIn('id', $ids)->count();
        abort_unless($owned === count(array_unique($ids)), 404);

        // One transaction, so names made for a change that's then refused don't stay behind.
        [$set, $add, $remove, $changed] = DB::transaction(function () use ($workspace, $type, $ids, $data) {
            $set = array_key_exists('set', $data) && $data['set'] !== null ? Tags::resolve($workspace, $data['set'], create: true, errorKey: 'set') : null;
            $add = Tags::resolve($workspace, $data['add'] ?? [], create: true, errorKey: 'add');
            $remove = Tags::resolve($workspace, $data['remove'] ?? [], errorKey: 'remove');

            return [$set, $add, $remove, Tags::change($workspace, $type, $ids, $set, $add, $remove)];
        });
        if ($changed === 0) {
            AuditContext::nothingChanged();
        } else {
            Activity::record($workspace, 'tags.assign', null, meta: array_filter([
                'type' => $type,
                'count' => $changed,
                'added' => implode(', ', [...($set?->pluck('name')->all() ?? []), ...$add->pluck('name')->all()]),
                'removed' => implode(', ', $remove->pluck('name')->all()),
            ], fn ($value) => $value !== ''));
        }

        return back();
    }
}
