<?php

namespace App\Support\Deploys;

use App\Http\Controllers\AppVersionController;
use App\Models\DaemonJob;
use App\Models\DeploySource;
use App\Models\Machine;
use App\Support\DeploySources\DeploySourcePacker;
use Illuminate\Validation\ValidationException;

/**
 * An app's domains changed in place: its last deploy is sent again with
 * new domains and nothing else changed (image, settings, files, volumes,
 * limits), so it never has to be set up again. Shared by the service page
 * and the set_app_domain tool.
 */
final class AppDomainChange
{
    public const MAX_OTHER_DOMAINS = 20;

    public function __construct(private readonly DeploySourcePacker $packer) {}

    /**
     * Whether the app can be sent again as it is: an image or a Git
     * repository can always be fetched again, an upload only while it's kept.
     *
     * @param  array<string, mixed>  $job
     */
    public static function possible(array $job, int $workspaceId): bool
    {
        return self::needsSource($job) === false || self::source($job, $workspaceId) !== null;
    }

    /**
     * The job that serves the app at its new domains, and which settings
     * had the old domain swapped for the new one.
     *
     * @param  list<string>|null  $others  more domains it also answers on; null keeps the ones it has
     * @return array{job: array<string, mixed>, domains: list<string>, moved: list<string>}
     *
     * @throws ValidationException
     */
    public function job(Machine $machine, DaemonJob $last, string $domain, ?bool $wildcard, ?array $others, bool $moveSettings): array
    {
        $job = (array) $last->command['job'];
        $service = (string) $last->service;
        $old = array_values(array_filter((array) ($job['domains'] ?? []), 'is_string'));
        $oldPlain = DeployRequest::plainDomains($old);
        $oldMain = $oldPlain[0] ?? null;
        $domain = strtolower($domain);

        $wildcard ??= DeployRequest::isWildcard($old);
        $others = self::others($others ?? array_slice($oldPlain, 1), $domain);
        $domains = [...DeployRequest::domains($domain, $wildcard), ...$others];
        if ($old === $domains) {
            throw ValidationException::withMessages(['domain' => 'It’s already on that domain.']);
        }

        DeployRequest::assertWildcard($machine, $domain, $wildcard);
        DeployRequest::assertDomainsFree($machine, [$domain => 'domain', ...array_fill_keys($others, 'others')], $service);

        $source = null;
        if (self::needsSource($job)) {
            $source = self::source($job, $machine->workspace_id);
            if ($source === null) {
                throw ValidationException::withMessages(['domain' => 'The uploaded code for this app has been cleared. Upload it again as a new version, then change the domain.']);
            }
        }

        // Only the main domain moves: the others stay what they were.
        $moved = [];
        if ($moveSettings && $oldMain !== null && $oldMain !== $domain) {
            $moved = AppVersionController::mentions($last);
            $pattern = DeployRequest::hostPattern($oldMain);
            $swap = fn ($value) => is_string($value) ? (string) preg_replace($pattern, $domain, $value) : $value;
            $job['env'] = array_map($swap, $job['env'] ?? []);
            // An image app's only file is FROM <image>@<digest>: the image
            // stays where it is, whatever host its registry is on.
            if (! AppDeploys::isImage($job)) {
                $job['files'] = array_map($swap, $job['files'] ?? []);
            }
        }

        // A ready-made service's first domain: its settings had the machine's own address in them.
        if ($oldMain === null && AppDeploys::isStack($job) && is_int($job['port'] ?? null)) {
            $before = ($machine->ip_address ?: 'localhost').':'.$job['port'];
            $scheme = ($job['https'] ?? true) === false ? 'http://' : 'https://';
            $pattern = '/(?:(https?:\/\/)|(?<![A-Za-z0-9.:-]))'.preg_quote($before, '/').'(?![0-9])/';
            $job['env'] = array_map(
                fn ($value) => is_string($value) ? (string) preg_replace_callback($pattern, fn (array $m) => (($m[1] ?? '') === '' ? '' : $scheme).$domain, $value) : $value,
                $job['env'] ?? [],
            );
        }

        $job['domains'] = $domains;
        if ($source !== null) {
            $job['commit'] = $this->packer->recommit($source, $oldMain === $domain ? 'Changed domains' : 'Moved to '.$domain);
        }

        return ['job' => $job, 'domains' => $domains, 'moved' => $moved];
    }

    /**
     * The deploy a domain change sends again: the version that's live, so a
     * rolled-back app stays on the version it was rolled back to. The
     * newest app deploy when the live one isn't known.
     */
    public static function liveDeployOf(Machine $machine, string $service): ?DaemonJob
    {
        $live = AppReleases::live($machine)[$service] ?? null;
        $deploys = DaemonJob::query()
            ->where('machine_id', $machine->id)
            ->where('kind', 'deploy')
            ->where('service', $service)
            ->where('state', 'succeeded')
            ->latest()
            ->get()
            ->filter(fn (DaemonJob $job) => AppDeploys::isApp($job->command['job'] ?? null));

        $isLive = fn (DaemonJob $job) => filled($live) && str_starts_with(strtolower((string) ($job->command['job']['commit'] ?? '')), strtolower($live));

        return $deploys->first($isLive) ?? $deploys->first() ?? self::stackDeploy($machine, $service);
    }

    /** A ready-made service takes a domain too, when it has a page to open. */
    private static function stackDeploy(Machine $machine, string $service): ?DaemonJob
    {
        $deploy = AppDeploys::stackDeploy($machine, $service);

        return $deploy !== null && AppDeploys::isWeb($deploy) ? $deploy : null;
    }

    /**
     * @param  array<int, mixed>  $others
     * @return list<string>
     *
     * @throws ValidationException
     */
    private static function others(array $others, string $main): array
    {
        $clean = [];
        foreach ($others as $other) {
            $other = DeployRequest::bareDomain($other);
            if (! is_string($other) || $other === '' || $other === $main) {
                continue;
            }
            if (strlen($other) > 253 || preg_match(DeployRequest::DOMAIN_PATTERN, $other) !== 1) {
                throw ValidationException::withMessages(['others' => "{$other} isn’t a domain. Enter one like www.example.com."]);
            }
            $clean[$other] = true;
        }
        if (count($clean) > self::MAX_OTHER_DOMAINS) {
            throw ValidationException::withMessages(['others' => 'An app can have up to '.self::MAX_OTHER_DOMAINS.' other domains.']);
        }

        return array_keys($clean);
    }

    /** @param  array<string, mixed>  $job */
    private static function needsSource(array $job): bool
    {
        if (AppDeploys::isImage($job) || AppDeploys::isStack($job)) {
            return false;
        }
        $repo = $job['repo'] ?? null;

        return blank($repo) || str_contains((string) $repo, '/api/deploy-sources/');
    }

    /** @param  array<string, mixed>  $job */
    private static function source(array $job, int $workspaceId): ?DeploySource
    {
        $source = DeploySource::fromRepoUrl($job['repo'] ?? null);

        return $source !== null && $source->workspace_id === $workspaceId && $source->usable() ? $source : null;
    }
}
