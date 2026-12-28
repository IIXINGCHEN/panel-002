<?php

namespace App\Support\Projects;

use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Project;
use App\Models\ProjectNode;
use App\Support\Deploys\AppDeploys;
use App\Support\Deploys\DeployRequest;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * A project's icon is the favicon of its site. projects:icons looks it up
 * for every project whose icon_due_at has passed: after a deploy (which is
 * also how a domain changes) or a rollback, when an app joins or leaves, a
 * few more times while there's no icon yet, and once a week after that.
 */
final class ProjectIcons
{
    /** Minutes until the next try after each lookup that found no icon. */
    private const array RETRY = [5, 30, 120, 720, 1440];

    private const int REFRESH = 7 * 1440;

    public const array TYPES = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif', 'ico' => 'image/x-icon', 'svg' => 'image/svg+xml'];

    public function __construct(private readonly SiteFavicon $favicon) {}

    public static function due(int $projectId): void
    {
        Project::query()->whereKey($projectId)->toBase()->update(['icon_due_at' => now(), 'icon_misses' => 0]);
    }

    public static function deployFinished(DaemonJob $job): void
    {
        if ($job->state !== 'succeeded') {
            return;
        }
        ProjectNode::query()->where('machine_id', $job->machine_id)->where('name', $job->service)->where('kind', 'app')
            ->distinct()->pluck('project_id')->each(self::due(...));
    }

    /** Before its apps leave their projects with it: they go without a ProjectNode event. */
    public static function machineLeaving(Machine $machine): void
    {
        ProjectNode::query()->where('machine_id', $machine->id)->where('kind', 'app')
            ->distinct()->pluck('project_id')->each(self::due(...));
    }

    public function refresh(Project $project): void
    {
        $due = $project->icon_due_at;
        $host = self::host($project);
        $found = null;
        // A site that's down keeps the icon it had, unless that came from another domain.
        $keep = false;
        if ($host !== null) {
            try {
                $found = $this->favicon->find($host);
            } catch (RuntimeException) {
                $keep = $host === $project->icon_host;
            }
        }

        $old = $project->icon_path;
        $path = $keep ? $old : null;
        if ($found !== null) {
            $path = self::folder($project->workspace_id).'/'.Str::random(40).'.'.$found['extension'];
            if (! self::disk()->put($path, $found['bytes'])) {
                throw new RuntimeException('Couldn’t save the project’s icon.');
            }
        }
        $misses = $found === null ? min($project->icon_misses + 1, 255) : 0;

        // Not when a deploy asked for another look in the meantime: that one's
        // answer counts, and it may have replaced the old icon already.
        $saved = Project::query()->whereKey($project->id)->where('icon_due_at', $due)->toBase()->update([
            'icon_path' => $path,
            'icon_host' => $path === null ? null : $host,
            'icon_misses' => $misses,
            'icon_due_at' => $host === null ? null : now()->addMinutes($misses === 0 ? self::REFRESH : self::RETRY[$misses - 1] ?? self::REFRESH),
        ]);

        // The file nothing points to now: the new one if it wasn't saved, else the one it replaced.
        $gone = $saved === 0 ? $path : $old;
        if ($gone !== null && $path !== $old) {
            self::disk()->delete($gone);
        }
    }

    /**
     * The main domain of the first app that has one, production first. Previews
     * don't count: they come and go.
     */
    public static function host(Project $project): ?string
    {
        $environments = $project->environments()->whereNull('pull_request')->pluck('id')->flip();
        $apps = $project->nodes()->where('kind', 'app')->with(['machine', 'project'])->orderBy('id')->get()
            ->reject(fn (ProjectNode $node) => $node->machineMoved())
            ->filter(fn (ProjectNode $node) => $node->environment_id === null || $environments->has($node->environment_id))
            ->sortBy(fn (ProjectNode $node) => $environments[$node->environment_id] ?? 0);

        foreach ($apps as $app) {
            $deploy = DaemonJob::query()->where('machine_id', $app->machine_id)->where('kind', 'deploy')->where('service', $app->name)
                ->where('state', 'succeeded')->latest()->limit(20)->get()
                ->first(fn (DaemonJob $job) => AppDeploys::isApp($job->command['job'] ?? null));
            $domain = DeployRequest::plainDomains(array_values((array) ($deploy->command['job']['domains'] ?? [])))[0] ?? null;
            if ($domain !== null) {
                return strtolower($domain);
            }
        }

        return null;
    }

    public static function url(Project $project): ?string
    {
        return $project->icon_path === null ? null
            : $project->workspace->url("projects/{$project->uid}/icon").'?v='.substr(sha1($project->icon_path), 0, 12);
    }

    public static function folder(int $workspaceId): string
    {
        return "project-icons/{$workspaceId}";
    }

    /** Not the public disk: an SVG opened there could run its scripts as the panel. */
    public static function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
