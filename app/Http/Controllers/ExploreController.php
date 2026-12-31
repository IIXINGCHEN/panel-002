<?php

namespace App\Http\Controllers;

use App\Models\ChartDashboard;
use App\Models\Workspace;
use App\Support\Assistant\AssistantAllowance;
use App\Support\Audit\NotAudited;
use App\Support\Explore\Ask;
use App\Support\Explore\ExploreError;
use App\Support\Explore\Scope;
use App\Support\Explore\Sources;
use App\Support\Explore\Tiles;
use App\Support\Explore\Why;
use App\Support\Explore\Words;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/** Monitoring › Explore: charts out of anything the panel has readings of. */
class ExploreController extends Controller
{
    /** How long one request goes on answering for, in seconds. */
    private const int TOGETHER = 15;

    public function index(Workspace $workspace): Response
    {
        return Inertia::render('workspace/Explore', [
            'workspace' => $workspace->toPageProps(),
            'sources' => Sources::catalogue(new Scope($workspace)),
            'dashboards' => $workspace->chartDashboards()->orderBy('name')->get(['id', 'name'])->map(fn (ChartDashboard $one) => ['id' => $one->id, 'name' => $one->name])->values(),
            'canManage' => Gate::allows('manageMachines', $workspace),
            'ai' => Words::ready($workspace),
        ]);
    }

    #[NotAudited('Reads figures for a chart; nothing changes')]
    public function run(Request $request, Workspace $workspace): JsonResponse
    {
        $request->validate([
            'text' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'query' => ['sometimes', 'nullable', 'array'],
            'range' => ['sometimes', 'nullable', 'string', 'max:6'],
            'from' => ['sometimes', 'nullable', 'integer'],
            'to' => ['sometimes', 'nullable', 'integer'],
            'compare' => ['sometimes', 'boolean'],
            'filters' => ['sometimes', 'nullable', 'array', 'max:10'],
        ]);

        return self::told(fn () => (new Ask($workspace))->answer($request->all()));
    }

    /** Every chart on a page in one request. Each answer is sent as soon as it's there, as a line of JSON. */
    #[NotAudited('Reads figures for charts; nothing changes')]
    public function charts(Request $request, Workspace $workspace): StreamedResponse
    {
        $request->validate([
            'charts' => ['required', 'array', 'list', 'max:'.Tiles::MOST],
            'charts.*' => ['required', 'array'],
            'charts.*.text' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'charts.*.query' => ['sometimes', 'nullable', 'array'],
            'charts.*.range' => ['sometimes', 'nullable', 'string', 'max:6'],
            'charts.*.from' => ['sometimes', 'nullable', 'integer'],
            'charts.*.to' => ['sometimes', 'nullable', 'integer'],
            'charts.*.compare' => ['sometimes', 'boolean'],
            'charts.*.filters' => ['sometimes', 'nullable', 'array', 'max:10'],
        ]);
        $charts = (array) $request->input('charts');

        return response()->stream(function () use ($workspace, $charts): void {
            $ask = new Ask($workspace);
            $started = hrtime(true);
            foreach ($charts as $i => $chart) {
                try {
                    $line = ['said' => $ask->answer((array) $chart)];
                } catch (ExploreError $e) {
                    $line = ['message' => __($e->getMessage()), 'at' => $e->at];
                } catch (Throwable $e) {
                    report($e);
                    $line = ['message' => __('This chart didn’t load.'), 'at' => null];
                }
                echo json_encode(['i' => $i, ...$line], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
                // Whatever is left is asked for again, so slow charts don't hold on to the panel.
                if (connection_aborted() === 1 || hrtime(true) - $started > self::TOGETHER * 1_000_000_000) {
                    return;
                }
            }
        }, 200, ['Content-Type' => 'application/x-ndjson', 'Cache-Control' => 'no-store', 'X-Accel-Buffering' => 'no']);
    }

    /** What someone wants to see, in their own words, as a query. */
    #[NotAudited('Writes a query; nothing changes')]
    public function words(Request $request, Workspace $workspace, Words $words): JsonResponse
    {
        $data = $request->validate([
            'words' => ['required', 'string', 'max:500'],
            'text' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'range' => ['sometimes', 'nullable', 'string', 'max:6'],
        ]);
        if (($why = AssistantAllowance::take($workspace)) !== null) {
            return response()->json(['message' => $why], 429);
        }
        try {
            return self::told(fn () => $words->write($workspace, trim($data['words']), $data['text'] ?? null, $data['range'] ?? null));
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }
    }

    /** Whether the figure moved, when, what's behind it and what else happened then. */
    #[NotAudited('Works out why a figure changed; nothing changes')]
    public function why(Request $request, Workspace $workspace): JsonResponse
    {
        $request->validate([
            'text' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'query' => ['sometimes', 'nullable', 'array'],
            'range' => ['sometimes', 'nullable', 'string', 'max:6'],
            'from' => ['sometimes', 'nullable', 'integer'],
            'to' => ['sometimes', 'nullable', 'integer'],
            'filters' => ['sometimes', 'nullable', 'array', 'max:10'],
            'stretch' => ['sometimes', 'nullable', 'array:from,to'],
            'stretch.from' => ['required_with:stretch', 'integer'],
            'stretch.to' => ['required_with:stretch', 'integer', 'gt:stretch.from'],
        ]);

        return self::told(fn () => ['why' => Why::answer($workspace, $request->all())]);
    }

    #[NotAudited('Suggests values to filter by; nothing changes')]
    public function values(Request $request, Workspace $workspace): JsonResponse
    {
        $data = $request->validate([
            'source' => ['required', 'string', 'max:20'],
            'field' => ['required', 'string', 'max:120'],
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
            'range' => ['sometimes', 'nullable', 'string', 'max:6'],
        ]);

        return self::told(fn () => ['values' => (new Ask($workspace))->values($data['source'], $data['field'], (string) ($data['search'] ?? ''), $data['range'] ?? Ask::USUAL_RANGE)]);
    }

    /** @param  \Closure(): array<string, mixed>  $work */
    private static function told(\Closure $work): JsonResponse
    {
        try {
            return response()->json($work());
        } catch (ExploreError $e) {
            return response()->json(['message' => __($e->getMessage()), 'at' => $e->at], 422);
        }
    }
}
