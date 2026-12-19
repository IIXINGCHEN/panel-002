<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\MarketplaceSubmission;
use App\Models\Workflow;
use App\Models\Workspace;
use App\Support\Audit\Audited;
use App\Support\ServiceTemplates\ServiceTemplate;
use App\Support\ServiceTemplates\ServiceTemplateCatalog;
use App\Support\Workflows\WorkflowTemplates;
use App\Support\Workspaces\DashboardRail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * The marketplace, in the dashboard: every app ServerOS can deploy and every automation it can set
 * up, ready to use on this workspace's machines, plus what people have shared and a way to share
 * your own. What's shared waits for a review before anyone else sees it.
 */
class MarketplaceController extends Controller
{
    /** Patterns ServerOS takes as an app's source: a public Git repository, or a container image. */
    private const string REPO = '#^https://(github\.com|gitlab\.com|bitbucket\.org|codeberg\.org)/[\w.-]+/[\w.-]+/?$#';

    private const string IMAGE = '#^[a-z0-9][a-z0-9._/-]*(:[\w.-]+)?(@sha256:[a-f0-9]{64})?$#';

    public function index(Request $request, Workspace $workspace, ServiceTemplateCatalog $catalog): Response
    {
        $canDeploy = Gate::allows('manageMachines', $workspace);

        return Inertia::render('workspace/Marketplace', [
            'workspace' => $workspace->toPageProps(),
            'apps' => $catalog->forMarketing(),
            'featured' => ServiceTemplateCatalog::FEATURED,
            'categories' => ServiceTemplate::CATEGORIES,
            'automations' => $this->automations($workspace),
            'audiences' => WorkflowTemplates::AUDIENCES,
            'canDeploy' => $canDeploy,
            'canAutomate' => $canDeploy && $workspace->hasAutomations(),
            'machines' => $canDeploy
                ? $workspace->machines()->orderBy('name')->limit(200)->get()
                    ->map(fn ($m) => ['id' => $m->id, 'name' => $m->name, 'provider' => $m->provider, 'state' => DashboardRail::state($m)])->values()
                : [],
            'workflows' => $canDeploy ? $workspace->workflows()->orderBy('name')->get(['id', 'name'])->map(fn (Workflow $w) => ['id' => $w->id, 'name' => $w->name])->values() : [],
            'shared' => MarketplaceSubmission::query()->where('state', MarketplaceSubmission::PUBLISHED)
                ->latest('published_at')->limit(100)->get()
                ->map(fn (MarketplaceSubmission $s) => $this->row($s, false))->values(),
            'submissions' => MarketplaceSubmission::query()->where('workspace_id', $workspace->id)
                ->latest('id')->limit(50)->with('user:id,name')->get()
                ->map(fn (MarketplaceSubmission $s) => $this->row($s, true))->values(),
        ]);
    }

    #[Audited]
    public function submit(Request $request, Workspace $workspace): RedirectResponse
    {
        Gate::authorize('manageMachines', $workspace);
        $data = $request->validate([
            'kind' => ['required', Rule::in(['app', 'automation'])],
            'name' => ['required_if:kind,app', 'nullable', 'string', 'max:80'],
            'description' => ['required', 'string', 'min:20', 'max:500'],
            'category' => ['required_if:kind,app', 'nullable', Rule::in(ServiceTemplate::CATEGORIES)],
            'source' => ['required_if:kind,app', 'nullable', 'string', 'max:300', function (string $attribute, mixed $value, \Closure $fail) {
                if (is_string($value) && preg_match(self::REPO, $value) !== 1 && preg_match(self::IMAGE, $value) !== 1) {
                    $fail('Give a public repository on GitHub, GitLab, Bitbucket or Codeberg, or a container image like ghost:5.');
                }
            }],
            'workflow' => ['required_if:kind,automation', 'nullable', 'integer', Rule::exists('workflows', 'id')->where('workspace_id', $workspace->id)],
        ], [
            'description.min' => 'Say a little more about what it does: at least 20 characters.',
            'source.required_if' => 'Give the repository or image it deploys from.',
            'workflow.required_if' => 'Pick the workflow to share.',
        ]);

        $workflow = $data['kind'] === 'automation' ? $workspace->workflows()->findOrFail((int) $data['workflow']) : null;
        $submission = MarketplaceSubmission::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $request->user()?->id,
            'kind' => $data['kind'],
            'name' => $workflow->name ?? (string) $data['name'],
            'description' => $data['description'],
            'category' => $workflow === null ? $data['category'] : null,
            'source' => $workflow === null ? rtrim((string) $data['source'], '/') : null,
            'workflow_id' => $workflow?->id,
            // A copy of the steps as they are today, so later edits to the workflow don't change what was reviewed.
            'graph' => $workflow?->graph,
            'state' => MarketplaceSubmission::IN_REVIEW,
        ]);
        Activity::record($workspace, 'marketplace.submit', $submission->name, meta: ['kind' => $submission->kind]);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Sent {$submission->name} for review. It shows in the marketplace once it’s approved."]);

        return back();
    }

    /**
     * Every automation template, with its first steps by name: what it does, readable at a glance.
     *
     * @return list<array{key: string, audience: string, for: string, name: string, description: string, steps: list<array{kind: string, title: string}>}>
     */
    private function automations(Workspace $workspace): array
    {
        $out = [];
        $context = WorkflowTemplates::context($workspace);
        foreach (WorkflowTemplates::list() as $template) {
            if ($template['key'] === 'blank') {
                continue;
            }
            try {
                $nodes = WorkflowTemplates::build($template['key'], $workspace, $context)['graph']['nodes'];
            } catch (Throwable $e) {
                report($e);
                $nodes = [];
            }
            $out[] = [...$template, 'steps' => array_map(
                fn (array $node) => ['kind' => (string) ($node['kind'] ?? ''), 'title' => (string) ($node['title'] ?? '')],
                $nodes,
            )];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function row(MarketplaceSubmission $s, bool $own): array
    {
        return [
            'id' => $s->id,
            'kind' => $s->kind,
            'name' => $s->name,
            'description' => $s->description,
            'category' => $s->category,
            'source' => $s->source,
            'steps' => array_values(array_map(
                fn ($node) => ['kind' => (string) ($node['kind'] ?? ''), 'title' => (string) ($node['title'] ?? '')],
                array_filter((array) ($s->graph['nodes'] ?? []), 'is_array'),
            )),
            'state' => $own ? $s->state : null,
            'note' => $own ? $s->review_note : null,
            'by' => $own ? $s->user?->name : null,
            'at' => ($s->published_at ?? $s->created_at)->toIso8601String(),
        ];
    }
}
