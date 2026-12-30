<?php

namespace App\Mcp\Tools\Deploy;

use App\Http\Controllers\AppVersionController;
use App\Mcp\McpContext;
use App\Mcp\Schema;
use App\Mcp\ToolError;
use App\Models\DaemonJob;
use App\Models\DeploySource;
use App\Models\Machine;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\AppReleases;
use App\Support\Deploys\BuildSettings;
use App\Support\Deploys\DeployFailure;
use App\Support\ServiceTemplates\Runtimes;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class Deploys
{
    public function __construct(private readonly DaemonJobQueue $queue) {}

    public function requireAvailable(Machine $machine): void
    {
        if (($reason = $this->queue->unavailable($machine, 'deploy')) !== null) {
            throw new ToolError($reason);
        }
    }

    /**
     * The queue turns down a deploy that controls its machine (a
     * repository's own Compose file, a stack with the Docker socket) for a
     * connection that can't run commands: new, changed or sent again.
     *
     * @param  array<string, mixed>  $job
     */
    public function deploy(McpContext $context, Machine $machine, array $job, bool $noCache = false): DaemonJob
    {
        try {
            return $context->within(fn () => $this->queue->deploy($machine, $context->user, $job, noCache: $noCache));
        } catch (RuntimeException $e) {
            throw new ToolError($e->getMessage());
        }
    }

    public function retry(McpContext $context, DaemonJob $job): DaemonJob
    {
        try {
            return $context->within(fn () => $this->queue->retry($job, $context->user));
        } catch (RuntimeException $e) {
            throw new ToolError($e->getMessage());
        }
    }

    public static function appName(McpContext $context, Machine $machine, mixed $reference): string
    {
        $reference = trim((string) $reference);
        $name = str_starts_with($reference, 'app:') ? substr($reference, 4) : $reference;
        if ($name === '') {
            throw new ToolError('Say which app: the name it was deployed as (list_deploys shows them).');
        }

        if (DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'deploy')->where('service', $name)->exists()) {
            return $name;
        }

        try {
            $service = $context->service($machine, $reference);
        } catch (ToolError) {
            $service = null;
        }
        $project = (string) ($service['details']['compose_project'] ?? '');
        $found = $service['app'] ?? (str_starts_with($project, 'serveros-') ? substr($project, 9) : null);
        if (is_string($found) && $found !== '') {
            return $found;
        }

        $known = DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'deploy')
            ->whereNotNull('service')->distinct()->orderBy('service')->limit(20)->pluck('service');

        throw new ToolError($service !== null
            ? "{$service['display']} on {$machine->name} wasn’t deployed by ServerOS, so it has no deploys to work with."
            : "Nothing called “{$name}” was deployed on {$machine->name}.".($known->isNotEmpty() ? ' Deployed there: '.$known->implode(', ').'.' : ' list_deploys shows what was.'));
    }

    public static function lastCodeDeploy(Machine $machine, string $app): ?DaemonJob
    {
        return AppVersionController::lastDeployOf($machine, $app);
    }

    public static function lastDeploy(Machine $machine, string $app): ?DaemonJob
    {
        return self::lastCodeDeploy($machine, $app) ?? DaemonJob::query()
            ->where('machine_id', $machine->id)
            ->where('kind', 'deploy')
            ->where('service', $app)
            ->where('state', 'succeeded')
            ->latest()
            ->first();
    }

    public static function fromUpload(?string $repo): bool
    {
        return str_contains((string) $repo, '/api/deploy-sources/');
    }

    public static function publicRepo(?string $repo): ?string
    {
        return blank($repo) || self::fromUpload($repo) ? null : $repo;
    }

    public static function existing(Machine $machine, string $service): ?string
    {
        $active = DaemonJob::query()->where('machine_id', $machine->id)->where('kind', 'deploy')
            ->where('service', $service)->whereIn('state', ['queued', 'running'])->latest()->first();
        if ($active !== null) {
            return "A deploy of {$service} is already under way on {$machine->name} (job {$active->id}).";
        }

        foreach ($machine->inventory['services'] ?? [] as $found) {
            if (! is_array($found)) {
                continue;
            }
            $release = AppReleases::parse($found['name'] ?? null);
            if (($release['app'] ?? null) === $service || ($found['details']['compose_project'] ?? null) === "serveros-{$service}") {
                return "{$service} is already deployed on {$machine->name}.";
            }
        }

        return null;
    }

    /**
     * @param  array<string, string>  $liveIds
     * @return array<string, mixed>
     */
    public static function present(DaemonJob $job, McpContext $context, array $liveIds = [], int $logLines = 0): array
    {
        $spec = $job->command['job'] ?? null;
        $repo = is_array($spec) ? ($spec['repo'] ?? null) : null;
        $fromCode = filled($repo);
        $machine = $job->relationLoaded('machine') ? $job->machine : null;

        $row = [
            'id' => $job->id,
            'machine' => $machine === null ? ['id' => $job->machine_id] : ['id' => $machine->id, 'name' => $machine->name],
            'app' => $job->service,
            'state' => $job->state,
            'finished' => in_array($job->state, McpContext::FINISHED, true),
            'phase' => $job->phase,
            'progress' => $job->progress,
            'kind' => match (true) {
                ! is_array($spec) => null,
                $fromCode => 'app',
                default => 'stack',
            },
            'source' => match (true) {
                ! $fromCode => null,
                self::fromUpload($repo) => 'upload',
                default => 'git',
            },
            'repo' => self::publicRepo($repo),
            'commit' => $fromCode ? ($spec['commit'] ?? null) : null,
            'domains' => is_array($spec) ? array_values($spec['domains'] ?? []) : [],
            'port' => is_array($spec) ? ($spec['port'] ?? null) : null,
            'live' => ($liveIds[$job->service] ?? null) === $job->id,
            'by' => $job->startedByName(),
            'error' => $job->error === null ? null : array_filter([
                'phase' => $job->error['phase'] ?? null,
                'message' => $job->error['message'] ?? null,
                'nextStep' => $job->error['next_step'] ?? null,
                'explanation' => DeployFailure::explain($job),
            ]),
            'retryable' => $job->isRetryable(),
            'stale' => $job->isStale(),
            'createdAt' => $job->created_at?->toIso8601String(),
            'finishedAt' => $job->finished_at?->toIso8601String(),
            'url' => $context->url("/machines/{$job->machine_id}?job={$job->id}"),
        ];
        if ($logLines > 0) {
            $log = array_values($job->log ?? []);
            $row['log'] = array_slice($log, -$logLines);
            $row['logLines'] = count($log);
        }

        return $row;
    }

    public static function upload(?string $repo): ?DeploySource
    {
        return self::fromUpload($repo) ? DeploySource::fromRepoUrl($repo) : null;
    }

    public static function explain(ValidationException $e): string
    {
        $lines = [];
        foreach ($e->validator->errors()->messages() as $key => $messages) {
            $message = (string) Arr::first($messages);
            $lines[] = str_starts_with($key, 'env.') ? substr($key, 4).': '.$message : $message;
        }

        return implode(' ', $lines);
    }

    public static function check(Closure $check): mixed
    {
        try {
            return $check();
        } catch (ValidationException $e) {
            throw new ToolError(self::explain($e));
        }
    }

    /**
     * The `build` argument: how an app is built and run, as the app's build
     * settings in the dashboard have it. Every field may be left out.
     *
     * @return array<string, mixed>
     */
    public static function buildSchema(string $description): array
    {
        $text = fn (string $what, int $max = BuildSettings::MAX_COMMAND) => ['type' => ['string', 'null'], 'description' => $what, 'maxLength' => $max];

        return [...Schema::object([
            'method' => Schema::string('How the image is made: railpack (Railpack works it out, no Dockerfile needed), dockerfile (the repository’s Dockerfile), compose (its Compose file) or image (a prebuilt image). Railpack and image need an up-to-date daemon.', BuildSettings::METHODS),
            'dockerfile' => $text('dockerfile: the Dockerfile’s path in the repository (default Dockerfile).', 200),
            'target' => $text('dockerfile: the build stage to build (docker build --target).', 128),
            'compose_file' => $text('compose: the Compose file’s path in the repository (default compose.yaml).', 200),
            'image' => $text('image: the image to run, like ghcr.io/you/app:1.4. Private images use the workspace’s registry logins.', 300),
            'install_command' => $text('railpack: replaces the install command it works out.'),
            'build_command' => $text('railpack: replaces the build command it works out.'),
            'start_command' => $text('railpack: replaces the start command it works out.'),
            'base_dir' => $text('The app’s folder in its repository, for a monorepo, like apps/web.', 200),
            'port' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 65535, 'description' => 'The port it listens on in its container. Null on an up-to-date daemon reads the image’s EXPOSE (or what a Compose file publishes).'],
            'health' => [...Schema::object([
                'enabled' => Schema::boolean('Check the new version answers before switching to it (default on). Off only checks it keeps running.'),
                'path' => Schema::string('The path to ask, like / or /health.', maxLength: 200),
                'expected_status' => Schema::integer('The HTTP status that counts as up; 0 for any answer below 500.', 0, 599),
                'timeout_secs' => Schema::integer('Seconds each try may take.', 1, 120),
                'retries' => Schema::integer('Failed tries allowed after the start period.', 1, 60),
                'start_period_secs' => Schema::integer('Seconds it gets to boot before failed tries count.', 0, 900),
                'interval_secs' => ['type' => ['integer', 'null'], 'minimum' => 1, 'maximum' => 300, 'description' => 'Seconds between tries.'],
            ]), 'description' => 'The health check before a new version takes over.'],
            'volumes' => Schema::array(Schema::object([
                'name' => Schema::string('Lowercase letters, digits, dots, dashes and underscores, like data.', maxLength: 63),
                'path' => Schema::string('The folder in the container, like /data.', maxLength: 500),
            ], ['name', 'path']), 'Named volumes kept between deploys.', BuildSettings::MAX_VOLUMES),
            'overlap' => Schema::boolean('Keep the live version running while a new one starts, though both can write to its volumes (default off: an app that writes to a volume is stopped first, so it’s down while the new version starts). Only for an app that’s safe to run twice on the same files, like a site that keeps uploads. Never turn it on for a database: it loses data.'),
            'release_command' => $text('Run once in the new version before it serves (migrations, say). If it fails, the deploy fails and the live version keeps serving.'),
            'post_deploy_command' => $text('Run in the new container once it’s live. A failure is only a warning.'),
            'submodules' => Schema::boolean('Fetch the repository’s submodules (default on).'),
            'lfs' => Schema::boolean('Fetch its Git LFS files (default on).'),
            'versions' => [...Schema::object(array_combine(Runtimes::keys(), array_map(
                fn (string $key) => Schema::string(Runtimes::label($key).'’s version.', Runtimes::versions($key)),
                Runtimes::keys(),
            ))), 'description' => 'The language versions to build on, like {"php": "8.4", "node": "22"}. For apps built from a framework template (and, as they’re first deployed, by Railpack); an app with its own Dockerfile sets them there.'],
        ]), 'description' => $description];
    }

    /** @return array<string, mixed> */
    public static function envFlagsSchema(): array
    {
        return ['type' => 'object', 'description' => 'Where each setting goes, by name: "runtime" (only the running app), "build" (only the build: Dockerfile ARGs, Railpack’s build) or "both" (the default). Needs an up-to-date daemon for anything but both.', 'additionalProperties' => ['type' => 'string', 'enum' => ['build', 'runtime', 'both']]];
    }

    /** @return array<string, list<mixed>> */
    public static function buildRules(): array
    {
        return ['build' => ['sometimes', 'nullable', 'array'], ...BuildSettings::rules('build.'), ...BuildSettings::flagRules()];
    }

    /** @return array<string, mixed> */
    public static function waitSchema(): array
    {
        return Schema::integer('Seconds to wait before answering (0–25, default 0). Deploys usually take a few minutes, so this mostly catches early failures: follow the job with get_job or list_deploys.', 0, McpContext::MAX_WAIT_SECONDS);
    }

    /** @return list<string> */
    public static function waitRules(): array
    {
        return ['sometimes', 'integer', 'min:0', 'max:'.McpContext::MAX_WAIT_SECONDS];
    }

    /** @return Closure(string, mixed, Closure): void */
    public static function reference(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! (is_string($value) && trim($value) !== '') && ! is_int($value)) {
                $fail("The {$attribute} must be an id or a name.");
            }
        };
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'service.required' => 'Give the name to deploy it as, like my-app.',
            'service.regex' => 'name must start with a letter and use only lowercase letters, digits and dashes, like my-app.',
            'service.max' => 'name can be at most 63 characters.',
            'repo.required' => 'Give the repository’s HTTPS address, like https://github.com/you/app.git.',
            'repo.url' => 'repo must be a URL, like https://github.com/you/app.git.',
            'commit.required' => 'Give the commit to deploy (ref).',
            'commit.regex' => 'ref must be a branch, a tag or a full 40-character commit.',
            'port.required' => 'Give the port the app listens on inside its container.',
            'port.between' => 'port must be between 1 and 65535.',
            'port.integer' => 'port must be a whole number.',
            'health_path.regex' => 'health_path must be a path starting with /, like /health.',
            'domain.regex' => 'Enter a domain like app.example.com.',
            'env.array' => 'env must be an object of setting names to values.',
            'env.*.max' => 'Each setting can be at most 64 KB.',
            'env.*.string' => 'Each setting must be text (or true/false for the ones to accept).',
            'extra_env.max' => 'extra_env can be at most 512 KB.',
        ];
    }
}
