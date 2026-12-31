<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\ChartDashboard;
use App\Models\Workspace;
use App\Support\Audit\Audited;
use App\Support\Explore\Ask;
use App\Support\Explore\DashboardTemplates;
use App\Support\Explore\Scope;
use App\Support\Explore\Sources;
use App\Support\Explore\Tiles;
use App\Support\Explore\Window;
use App\Support\Explore\Words;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Monitoring › Dashboards: charts people put together themselves. */
class ChartDashboardController extends Controller
{
    public const int MOST = 100;

    /** Charts that fit on a big screen. */
    private const int AHEAD = 12;

    public function index(Request $request, Workspace $workspace): Response|JsonResponse
    {
        if ($request->wantsJson()) {
            // Only their names, for putting a chart on one from somewhere else.
            return response()->json(['dashboards' => $workspace->chartDashboards()->orderBy('name')->get(['id', 'name'])->map->only('id', 'name')->values()]);
        }
        $dashboards = $workspace->chartDashboards()->with('user:id,name')->orderBy('name')->get();

        return Inertia::render('workspace/Dashboards', [
            'workspace' => $workspace->toPageProps(),
            'dashboards' => $dashboards->map(fn (ChartDashboard $one) => [
                'id' => $one->id,
                'name' => $one->name,
                'description' => $one->description,
                'charts' => count(array_filter($one->tiles, fn (array $tile) => $tile['kind'] === 'chart')),
                'about' => array_values(array_unique(array_filter(array_map(fn (array $tile) => $tile['query']['source'] ?? null, $one->tiles)))),
                'by' => $one->user?->name,
                'updatedAt' => $one->updated_at?->toIso8601String(),
            ])->values(),
            'templates' => DashboardTemplates::props(),
            'sources' => array_map(fn (string $class) => ['key' => $class::KEY, 'label' => $class::label()], Sources::ALL),
            'canManage' => Gate::allows('manageMachines', $workspace),
            'ai' => Words::ready($workspace),
        ]);
    }

    #[Audited]
    public function store(Request $request, Workspace $workspace): RedirectResponse
    {
        Gate::authorize('manageMachines', $workspace);
        $data = $request->validate([
            'name' => ['nullable', 'required_without:template', 'string', 'max:80'],
            'template' => ['nullable', 'string', Rule::in(DashboardTemplates::keys())],
            'tiles' => ['sometimes', 'array', 'max:'.Tiles::MOST],
        ]);
        self::room($workspace);
        $made = filled($data['template'] ?? null) ? DashboardTemplates::make($data['template']) : ['name' => '', 'description' => null, 'looks_back' => '24h', 'tiles' => $data['tiles'] ?? []];
        $dashboard = $workspace->chartDashboards()->create([
            ...$made,
            'name' => filled($data['name'] ?? null) ? trim($data['name']) : $made['name'],
            'tiles' => Tiles::check($made['tiles'], $workspace),
            'user_id' => $request->user()?->getAuthIdentifier(),
        ]);
        Activity::record($workspace, 'chart_dashboard.add', $dashboard->name);

        return redirect()->to($workspace->url('/monitors/dashboards/'.$dashboard->id.($dashboard->tiles === [] ? '?edit=1' : '')));
    }

    public function show(Request $request, Workspace $workspace, int $dashboard): Response
    {
        $found = $this->find($workspace, $dashboard);

        return Inertia::render('workspace/DashboardShow', [
            'workspace' => $workspace->toPageProps(),
            'dashboard' => self::props($found),
            'lately' => fn () => (object) self::lately($request, $workspace, $found),
            'sources' => Sources::catalogue(new Scope($workspace)),
            'canManage' => Gate::allows('manageMachines', $workspace),
            'ai' => Words::ready($workspace),
        ]);
    }

    /** Saves the whole dashboard. Someone who opened it before the last save is told, not written over. */
    #[Audited]
    public function update(Request $request, Workspace $workspace, int $dashboard): JsonResponse
    {
        Gate::authorize('manageMachines', $workspace);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:200'],
            'looks_back' => ['required', 'string', 'max:6'],
            'refresh' => ['required', 'integer', Rule::in([0, 30, 60, 300])],
            'filters' => ['nullable', 'array', 'max:10'],
            'tiles' => ['present', 'array'],
        ]);
        if (Window::seconds($data['looks_back']) === null) {
            throw ValidationException::withMessages(['looks_back' => __('Pick a length of time from 5 minutes to 90 days.')]);
        }

        return DB::transaction(function () use ($workspace, $dashboard, $data): JsonResponse {
            $found = $workspace->chartDashboards()->lockForUpdate()->findOrFail($dashboard);
            if ($found->version !== (int) $data['version']) {
                return response()->json(['message' => __('Someone else saved this dashboard while you were changing it. Load it again to see theirs.'), 'dashboard' => self::props($found)], 409);
            }
            $found->fill([
                'name' => trim($data['name']),
                'description' => filled($data['description'] ?? null) ? trim($data['description']) : null,
                'looks_back' => $data['looks_back'],
                'refresh' => (int) $data['refresh'],
                'filters' => Tiles::filters($data['filters'] ?? []) ?: null,
                'tiles' => Tiles::check($data['tiles'], $workspace, $found->tiles),
                'version' => $found->version + 1,
            ])->save();
            Activity::record($workspace, 'chart_dashboard.update', $found->name);

            return response()->json(['dashboard' => self::props($found)]);
        });
    }

    /** Puts a chart at the end of a dashboard, from Explore. */
    #[Audited]
    public function add(Request $request, Workspace $workspace, int $dashboard): JsonResponse
    {
        Gate::authorize('manageMachines', $workspace);
        $data = $request->validate(['tile' => ['required', 'array']]);

        return DB::transaction(function () use ($workspace, $dashboard, $data): JsonResponse {
            $found = $workspace->chartDashboards()->lockForUpdate()->findOrFail($dashboard);
            $found->forceFill(['tiles' => Tiles::check([...$found->tiles, [...$data['tile'], 'id' => null]], $workspace, $found->tiles), 'version' => $found->version + 1])->save();
            Activity::record($workspace, 'chart_dashboard.update', $found->name);

            return response()->json(['url' => $workspace->url('/monitors/dashboards/'.$found->id), 'name' => $found->name]);
        });
    }

    #[Audited]
    public function duplicate(Request $request, Workspace $workspace, int $dashboard): RedirectResponse
    {
        Gate::authorize('manageMachines', $workspace);
        self::room($workspace);
        $found = $this->find($workspace, $dashboard);
        $copy = $found->replicate(['version']);
        $copy->forceFill(['name' => mb_substr(__(':name copy', ['name' => $found->name]), 0, 80), 'user_id' => $request->user()?->getAuthIdentifier()])->save();
        Activity::record($workspace, 'chart_dashboard.add', $copy->name);

        return redirect()->to($workspace->url('/monitors/dashboards/'.$copy->id));
    }

    #[Audited]
    public function destroy(Workspace $workspace, int $dashboard): RedirectResponse
    {
        Gate::authorize('manageMachines', $workspace);
        $found = $this->find($workspace, $dashboard);
        $found->delete();
        Activity::record($workspace, 'chart_dashboard.remove', $found->name);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Deleted :name.', ['name' => $found->name])]);

        return redirect()->to($workspace->url('/monitors/dashboards'));
    }

    /**
     * What its first charts said last time, so there's something on them while the browser asks again.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function lately(Request $request, Workspace $workspace, ChartDashboard $dashboard): array
    {
        $ask = new Ask($workspace);
        $when = array_filter(array_map(fn (string $key) => is_string($request->query($key)) ? $request->query($key) : null, ['range' => 'range', 'from' => 'from', 'to' => 'to']));
        $filters = json_decode((string) $request->string('filters'), true);
        $filters = is_array($filters)
            ? array_map(fn (array $one) => ['field' => $one[0], 'op' => $one[1], 'value' => $one[2]], array_values(array_filter($filters, fn (mixed $one) => is_array($one) && array_is_list($one) && count($one) === 3)))
            : $dashboard->filters ?? [];
        $when = $when ?: ['range' => $dashboard->looks_back];
        $said = [];
        foreach (array_slice(array_filter($dashboard->tiles, fn (array $tile) => $tile['kind'] === 'chart'), 0, self::AHEAD) as $tile) {
            $said[$tile['id']] = $ask->last([
                'query' => $tile['query'] ?? [],
                ...(filled($tile['range'] ?? null) ? ['range' => $tile['range']] : $when),
                'filters' => $filters,
            ]);
        }

        return array_filter($said);
    }

    private function find(Workspace $workspace, int $id): ChartDashboard
    {
        return $workspace->chartDashboards()->findOrFail($id);
    }

    private static function room(Workspace $workspace): void
    {
        if ($workspace->chartDashboards()->count() >= self::MOST) {
            throw ValidationException::withMessages(['name' => __('This workspace has :count dashboards, the most it can have. Delete one first.', ['count' => self::MOST])]);
        }
    }

    /** @return array<string, mixed> */
    private static function props(ChartDashboard $one): array
    {
        return [
            'id' => $one->id, 'name' => $one->name, 'description' => $one->description, 'looksBack' => $one->looks_back, 'refresh' => $one->refresh,
            'filters' => $one->filters ?? [], 'tiles' => $one->tiles, 'version' => $one->version, 'updatedAt' => $one->updated_at?->toIso8601String(),
        ];
    }
}
