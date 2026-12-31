<?php

namespace App\Http\Controllers;

use App\Models\OtelCollector;
use App\Models\Workspace;
use App\Support\Explore\ExploreError;
use App\Support\Explore\Scope;
use App\Support\Explore\Sources;
use App\Support\Explore\Window;
use App\Support\Explore\Words;
use App\Support\Otel\AppMap;
use App\Support\Otel\Collectors;
use App\Support\Otel\OldReadings;
use App\Support\Otel\TraceCharts;
use App\Support\Otel\TraceReport;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class TraceController extends Controller
{
    private const string USUAL_RANGE = '24h';

    /** @var list<string> what the charts here are drawn from */
    private const array SOURCES = ['requests', 'calls', 'traces'];

    public function index(Request $request, Workspace $workspace): Response
    {
        $filters = $request->validate([
            'range' => ['sometimes', 'string', 'max:6'],
            'from' => ['sometimes', 'integer', 'min:1'],
            'to' => ['sometimes', 'integer', 'min:1'],
            'view' => ['sometimes', Rule::in(TraceCharts::VIEWS)],
            'show' => ['sometimes', Rule::in(['all', 'errors', 'slow'])],
            'app' => ['sometimes', 'nullable', 'string', 'max:120'],
            'q' => ['sometimes', 'nullable', 'string', 'max:160'],
        ]);
        $search = (string) ($filters['q'] ?? '');
        $app = filled($filters['app'] ?? null) ? (string) $filters['app'] : null;
        // A link to a search or to what failed goes to the list it's about.
        $view = $filters['view'] ?? ($search !== '' || isset($filters['show']) ? 'traces' : 'overview');
        $show = $view === 'errors' ? 'errors' : ($filters['show'] ?? 'all');
        $range = $filters['range'] ?? self::USUAL_RANGE;
        try {
            $window = isset($filters['from'], $filters['to'])
                ? Window::between((int) $filters['from'], (int) $filters['to'], OldReadings::step('otel_requests', (int) $filters['from'], TraceReport::EVERY))
                : Window::last($range, TraceReport::EVERY);
            $when = isset($filters['from'], $filters['to']) ? ['from' => (int) $filters['from'], 'to' => (int) $filters['to']] : ['range' => $range];
        } catch (ExploreError) {
            $window = Window::last(self::USUAL_RANGE, TraceReport::EVERY);
            $when = ['range' => self::USUAL_RANGE];
        }
        $report = new TraceReport($workspace, $window);
        $collectors = $workspace->otelCollectors()->with('machine')->get();

        return Inertia::render('workspace/Traces', [
            'workspace' => $workspace->toPageProps(),
            'ai' => Words::ready($workspace),
            'when' => $when,
            'view' => $view,
            'show' => $show,
            'app' => $app,
            'search' => $search,
            'collectors' => count($collectors),
            'waiting' => $this->waiting($collectors),
            'totals' => fn () => $report->totals($app),
            'chart' => fn () => $report->chart($app),
            'services' => fn () => $report->services(),
            'routes' => fn () => $app === null ? [] : $report->routes($app),
            'traces' => fn () => in_array($view, ['traces', 'errors'], true) ? $report->traces($app, $show, $search) : [],
            'map' => fn () => $view === 'map' ? AppMap::of($workspace, $window, $app) : null,
            'charts' => fn () => TraceCharts::for($view, $workspace, $app !== null),
            'sources' => fn () => array_values(array_filter(Sources::catalogue(new Scope($workspace)), fn (array $source) => in_array($source['key'], self::SOURCES, true))),
            'dashboards' => fn () => $workspace->chartDashboards()->orderBy('name')->get(['id', 'name'])->map->only(['id', 'name'])->values(),
            'canManage' => Gate::allows('manageMachines', $workspace),
            'keeps' => ['days' => (int) config('otel.keep_days'), 'counts' => (int) config('otel.count_days'), 'percent' => (int) config('otel.sample_percent'), 'slowMs' => (int) config('otel.slow_ms')],
        ]);
    }

    /**
     * Why nothing may ever come, when that's already clear from what's on the machines.
     *
     * @param  Collection<int, OtelCollector>  $collectors
     */
    private function waiting(Collection $collectors): ?string
    {
        return match (true) {
            $collectors->isEmpty() => null,
            $collectors->every(fn (OtelCollector $collector) => ! $collector->tracer) => 'opentelemetry',
            $collectors->every(fn (OtelCollector $collector) => ! Collectors::hasApps($collector->machine)) => 'apps',
            default => null,
        };
    }

    public function show(Workspace $workspace, string $trace): Response
    {
        return Inertia::render('workspace/TraceShow', [
            'workspace' => $workspace->toPageProps(),
            'ai' => Words::ready($workspace),
            'trace' => TraceReport::trace($workspace, strtolower($trace)) ?? abort(404),
        ]);
    }
}
