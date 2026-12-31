<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\ChartAlert;
use App\Models\ChartAlertEvent;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\Audit\Audited;
use App\Support\Explore\ChartAlerts;
use App\Support\Explore\Explore;
use App\Support\Explore\Query;
use App\Support\Explore\QueryText;
use App\Support\Explore\Scope;
use App\Support\Explore\Sources;
use App\Support\Explore\Words;
use App\Support\Monitors\AlertKinds;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/** Monitoring › Alerts: a chart, a limit, and who hears about it. */
class ChartAlertController extends Controller
{
    private const int EVENTS = 50;

    public function index(Workspace $workspace): Response
    {
        $scope = new Scope($workspace);

        return Inertia::render('workspace/ChartAlerts', [
            'workspace' => $workspace->toPageProps(),
            'alerts' => $workspace->chartAlerts()->orderByRaw("case state when 'over' then 0 else 1 end")->orderBy('name')->get()->map(fn (ChartAlert $alert) => self::props($alert, $scope))->values(),
            'sources' => Sources::catalogue($scope),
            'canManage' => Gate::allows('manageMachines', $workspace),
            'muted' => in_array('charts', AlertKinds::muted($workspace), true),
            'settings' => AlertKinds::props($workspace, Gate::allows('manageMachines', $workspace)),
            'most' => ChartAlerts::MOST,
        ]);
    }

    #[Audited]
    public function store(Request $request, Workspace $workspace): RedirectResponse
    {
        Gate::authorize('manageMachines', $workspace);
        if ($workspace->chartAlerts()->count() >= ChartAlerts::MOST) {
            throw ValidationException::withMessages(['name' => __('This workspace has :count alerts, the most it can have. Delete one first.', ['count' => ChartAlerts::MOST])]);
        }
        $alert = $workspace->chartAlerts()->create([...ChartAlerts::validate($request->all(), $workspace), 'user_id' => $request->user()?->getAuthIdentifier(), 'next_at' => now()]);
        Activity::record($workspace, 'chart_alert.add', $alert->name, meta: ['alert_id' => $alert->id]);
        self::first($alert, $workspace);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Watching :name.', ['name' => $alert->name])]);

        return redirect()->to($workspace->url('/monitors/alerts/'.$alert->id));
    }

    public function show(Workspace $workspace, int $alert): Response
    {
        $found = $this->find($workspace, $alert);
        $scope = new Scope($workspace);

        return Inertia::render('workspace/ChartAlertShow', [
            'workspace' => $workspace->toPageProps(),
            'alert' => self::props($found, $scope),
            'events' => $found->events()->latest('started_at')->limit(self::EVENTS)->get()->map(fn (ChartAlertEvent $event) => [
                'id' => $event->id, 'value' => $event->value, 'detail' => $event->detail, 'why' => $event->why,
                'startedAt' => $event->started_at->toIso8601String(), 'endedAt' => $event->ended_at?->toIso8601String(),
            ])->values(),
            'sources' => Sources::catalogue($scope),
            'canManage' => Gate::allows('manageMachines', $workspace),
            'ai' => Words::ready($workspace),
            'muted' => in_array('charts', AlertKinds::muted($workspace), true),
        ]);
    }

    #[Audited]
    public function update(Request $request, Workspace $workspace, int $alert): RedirectResponse
    {
        Gate::authorize('manageMachines', $workspace);
        $found = $this->find($workspace, $alert);
        ChartAlerts::change($found, ChartAlerts::validate($request->all(), $workspace));
        Activity::record($workspace, 'chart_alert.update', $found->name, meta: ['alert_id' => $found->id]);
        self::first($found, $workspace);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Saved.')]);

        return back();
    }

    #[Audited]
    public function pause(Request $request, Workspace $workspace, int $alert): RedirectResponse
    {
        Gate::authorize('manageMachines', $workspace);
        $paused = $request->boolean('paused');
        $found = $this->find($workspace, $alert);
        if ($found->paused === $paused) {
            AuditContext::nothingChanged();

            return back();
        }
        ChartAlerts::pause($found, $paused);
        Activity::record($workspace, $paused ? 'chart_alert.pause' : 'chart_alert.resume', $found->name, meta: ['alert_id' => $found->id]);

        return back();
    }

    #[Audited]
    public function destroy(Workspace $workspace, int $alert): RedirectResponse
    {
        Gate::authorize('manageMachines', $workspace);
        $found = $this->find($workspace, $alert);
        $found->delete();
        Activity::record($workspace, 'chart_alert.remove', $found->name);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Deleted :name.', ['name' => $found->name])]);

        return redirect()->to($workspace->url('/monitors/alerts'));
    }

    private function find(Workspace $workspace, int $id): ChartAlert
    {
        return $workspace->chartAlerts()->findOrFail($id);
    }

    /** Looked at straight away, so the page it opens on has a figure on it. */
    private static function first(ChartAlert $alert, Workspace $workspace): void
    {
        if (! $alert->paused) {
            app(ChartAlerts::class)->check($alert, new Explore($workspace));
        }
    }

    /** @return array<string, mixed> */
    private static function props(ChartAlert $alert, Scope $scope): array
    {
        try {
            $query = Query::from($alert->query, $scope);
            $figure = Sources::make($query->source, $scope)->measure($query->show[0], $query);
            $text = QueryText::write($query);
            $unit = $figure === null ? 'number' : $figure->unit;
            $label = $figure === null ? $query->show[0] : ($figure->of === null ? $figure->label : $figure->of.' '.$figure->label);
        } catch (Throwable) {
            // What it was about is gone: the last check says so.
            [$text, $unit, $label] = ['', 'number', (string) ($alert->query['show'][0] ?? '')];
        }

        return [
            'id' => $alert->id, 'name' => $alert->name, 'query' => $alert->query, 'text' => $text, 'figure' => $label, 'unit' => $unit,
            'looksBack' => $alert->looks_back, 'side' => $alert->limit_side, 'limit' => $alert->limit_value, 'every' => $alert->every,
            'paused' => $alert->paused, 'state' => $alert->state, 'value' => $alert->value, 'detail' => $alert->detail, 'error' => $alert->error,
            'checkedAt' => $alert->checked_at?->toIso8601String(), 'changedAt' => $alert->changed_at?->toIso8601String(),
        ];
    }
}
