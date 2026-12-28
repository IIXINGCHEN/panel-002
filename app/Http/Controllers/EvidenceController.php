<?php

namespace App\Http\Controllers;

use App\Enums\Feature;
use App\Models\AccessReview;
use App\Models\Activity;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Audit\Audited;
use App\Support\Evidence\EvidenceControls;
use App\Support\Evidence\EvidencePack;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Evidence for an audit: the page that sums up a period, the ZIP for SOC 2 or ISO 27001, and the
 * access reviews that go in it. For owners and admins, in workspaces that have evidence packs.
 */
class EvidenceController extends Controller
{
    /** The periods the page offers, in days back from today. */
    public const array PERIODS = ['quarter' => 90, 'half' => 182, 'year' => 365];

    public function index(Request $request, Workspace $workspace): Response
    {
        Gate::authorize('manageSettings', $workspace);
        [$period, $framework, $pack] = $this->choices($request, $workspace);
        $available = $workspace->hasFeature(Feature::EvidencePacks);

        return Inertia::render('workspace/Evidence', [
            'workspace' => $workspace->toPageProps(),
            'available' => $available,
            'period' => $period,
            'framework' => $framework,
            'frameworks' => collect(EvidencePack::FRAMEWORKS)->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])->values(),
            'from' => $pack->from->toIso8601String(),
            'to' => $pack->to->toIso8601String(),
            'earliest' => EvidencePack::earliest()->toDateString(),
            'today' => now()->utc()->toDateString(),
            'targets' => $pack->targets,
            'controls' => EvidenceControls::for($framework),
            'summary' => $available ? $pack->summary() : null,
            'access' => $available ? $pack->accessItems() : [],
            'reviews' => $available ? AccessReview::query()->where('workspace_id', $workspace->id)->latest('id')->limit(10)->get()->map(fn (AccessReview $r) => [
                'id' => $r->id,
                'at' => $r->created_at->toIso8601String(),
                'by' => $r->reviewer_name,
                'kept' => $r->kept,
                'removed' => $r->removed,
                'note' => $r->note,
            ])->values() : [],
        ]);
    }

    public function download(Request $request, Workspace $workspace): BinaryFileResponse
    {
        Gate::authorize('manageSettings', $workspace);
        abort_unless($workspace->hasFeature(Feature::EvidencePacks), 403, 'Evidence packs aren’t part of this workspace.');
        [$period, $framework, $pack] = $this->choices($request, $workspace);
        $user = $request->user();

        $path = $pack->zip($framework, $user instanceof User ? $user : null);
        Activity::record($workspace, 'evidence.export', null, meta: [
            'framework' => EvidencePack::FRAMEWORKS[$framework],
            'from' => $pack->from->toDateString(),
            'to' => $pack->to->toDateString(),
        ]);

        $name = 'evidence-'.Str::slug($workspace->name).'-'.$framework.'-'.($period === 'custom' ? $pack->from->toDateString().'-to-' : '').$pack->to->toDateString().'.zip';

        return response()->download($path, $name, ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    /**
     * Saves an access review. The list is taken from the workspace as it is now, not from the
     * browser, so what was reviewed is what was really there; the browser only says keep or remove.
     */
    #[Audited]
    public function storeReview(Request $request, Workspace $workspace): RedirectResponse
    {
        Gate::authorize('manageSettings', $workspace);
        abort_unless($workspace->hasFeature(Feature::EvidencePacks), 403, 'Evidence packs aren’t part of this workspace.');
        $data = $request->validate([
            'decisions' => ['required', 'array', 'max:2000'],
            'decisions.*.decision' => ['required', Rule::in(['keep', 'remove'])],
            'decisions.*.note' => ['nullable', 'string', 'max:300'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $items = [];
        foreach (EvidencePack::lastDays($workspace, 1)->accessItems() as $item) {
            $choice = $data['decisions'][$item['key']] ?? null;
            $items[] = [
                'key' => $item['key'],
                'kind' => $item['kind'],
                'name' => $item['name'],
                'detail' => $item['detail'],
                'decision' => is_array($choice) && ($choice['decision'] ?? null) === 'remove' ? 'remove' : 'keep',
                'note' => is_array($choice) && is_string($choice['note'] ?? null) && $choice['note'] !== '' ? $choice['note'] : null,
            ];
        }
        $removed = count(array_filter($items, fn (array $i) => $i['decision'] === 'remove'));

        AccessReview::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $user->id,
            'reviewer_name' => $user->name,
            'items' => $items,
            'kept' => count($items) - $removed,
            'removed' => $removed,
            'note' => $data['note'] ?? null,
        ]);
        Activity::record($workspace, 'access_review.done', null, meta: ['kept' => count($items) - $removed, 'removed' => $removed]);

        Inertia::flash('toast', ['type' => 'success', 'message' => $removed === 0
            ? 'Saved the access review. Everyone keeps their access.'
            : "Saved the access review. {$removed} marked to remove: take their access away on Members, API or the machine’s Access tab."]);

        return back();
    }

    /** Saves how many days the workspace's own policy gives a fix, by severity. */
    #[Audited]
    public function updateTargets(Request $request, Workspace $workspace): RedirectResponse
    {
        Gate::authorize('manageSettings', $workspace);
        abort_unless($workspace->hasFeature(Feature::EvidencePacks), 403, 'Evidence packs aren’t part of this workspace.');
        $rules = array_fill_keys(array_keys(EvidencePack::TARGET_DAYS), ['required', 'integer', 'min:1', 'max:365']);
        $data = array_map(intval(...), $request->validate($rules));
        $targets = array_replace(EvidencePack::TARGET_DAYS, $data);
        $before = EvidencePack::targetsFor($workspace);

        if ($targets !== $before) {
            $workspace->forceFill(['fix_targets' => $targets === EvidencePack::TARGET_DAYS ? null : $targets])->save();
            $changed = array_diff_assoc($targets, $before);
            Activity::record($workspace, 'evidence.targets', null, meta: ['from' => array_intersect_key($before, $changed), 'to' => $changed]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Saved the fix targets.']);

        return back();
    }

    /** @return array{0: string, 1: string, 2: EvidencePack} */
    private function choices(Request $request, Workspace $workspace): array
    {
        $data = $request->validate([
            'period' => ['nullable', Rule::in([...array_keys(self::PERIODS), 'custom'])],
            'from' => ['nullable', 'required_if:period,custom', 'date_format:Y-m-d'],
            'to' => ['nullable', 'required_if:period,custom', 'date_format:Y-m-d'],
            'framework' => ['nullable', Rule::in(array_keys(EvidencePack::FRAMEWORKS))],
        ]);
        $period = $data['period'] ?? 'quarter';

        return [$period, $data['framework'] ?? 'soc2', $period === 'custom'
            ? EvidencePack::between($workspace, $data['from'], $data['to'])
            : EvidencePack::lastDays($workspace, self::PERIODS[$period])];
    }
}
