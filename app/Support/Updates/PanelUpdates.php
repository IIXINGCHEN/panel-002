<?php

namespace App\Support\Updates;

use App\Mcp\Install\PanelReleases;
use App\Models\Activity;
use App\Models\PanelUpdate;
use App\Models\User;
use App\Models\Workspace;
use App\Support\DaemonUpdates;
use App\Support\InstallPing;
use App\Support\Machines\MachinePolicies;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * @phpstan-type Release array{version: string, url: string|null, publishedAt: string|null}
 * @phpstan-type Note array{version: string, url: string|null, publishedAt: string|null, name: string|null, summary: string, intro: string|null, changes: list<string>, security: bool}
 * @phpstan-type Check array{release: Release|null, versions: list<string>, notes: list<Note>, checkedAt: int, reached: bool}
 */
final class PanelUpdates
{
    public const LATEST = 'panel-updates:latest';

    public const UPDATER_SEEN = 'panel-updates:updater-seen';

    private const STALE_MINUTES = 30;

    /** How many of the newest releases each check keeps the notes of. */
    private const NOTES = 30;

    /** How many of those What's new lists. */
    private const WHATS_NEW = 10;

    public function __construct(private readonly DaemonUpdates $daemons) {}

    public static function current(): string
    {
        return InstallPing::version();
    }

    /** @return Check */
    public static function check(): array
    {
        $releases = self::fetch();
        $previous = is_array($releases) ? null : self::lastCheck();
        $check = [
            'release' => isset($releases[0]) ? array_intersect_key($releases[0], array_flip(['version', 'url', 'publishedAt'])) : $previous['release'] ?? null,
            'versions' => is_array($releases) ? array_column($releases, 'version') : ($previous['versions'] ?? []),
            'notes' => is_array($releases) ? array_slice($releases, 0, self::NOTES) : ($previous['notes'] ?? []),
            'checkedAt' => now()->getTimestamp(),
            'reached' => $releases !== false,
        ];
        Cache::forever(self::LATEST, $check);

        return $check;
    }

    /** @return Check|null */
    public static function lastCheck(): ?array
    {
        $check = Cache::get(self::LATEST);
        if (! is_array($check) || ! is_int($check['checkedAt'] ?? null)) {
            return null;
        }
        $release = $check['release'] ?? null;
        // Checks cached before the picker only have the latest release.
        $versions = $check['versions'] ?? [$release['version'] ?? null];

        return [
            'versions' => is_array($versions) ? array_values(array_filter($versions, self::validVersion(...))) : [],
            'release' => is_array($release) && self::validVersion($release['version'] ?? null) ? [
                'version' => $release['version'],
                'url' => is_string($release['url'] ?? null) ? $release['url'] : null,
                'publishedAt' => is_string($release['publishedAt'] ?? null) ? $release['publishedAt'] : null,
            ] : null,
            'notes' => self::validNotes($check['notes'] ?? null),
            'checkedAt' => $check['checkedAt'],
            'reached' => ($check['reached'] ?? true) === true,
        ];
    }

    /**
     * The newest releases for What's new on a self-hosted install, from the
     * last update check. Nothing is fetched here, so an install with no route
     * to GitHub gets an empty list, as before.
     *
     * @return list<array<string, mixed>>
     */
    public static function whatsNew(): array
    {
        $entries = [];
        foreach (array_slice(self::lastCheck()['notes'] ?? [], 0, self::WHATS_NEW) as $note) {
            $named = $note['name'] !== null && ltrim($note['name'], 'v') !== $note['version'];
            $entries[] = [
                'id' => count($entries) + 1,
                'title' => $named ? $note['name'] : 'ServerOS '.$note['version'],
                'slug' => $note['version'],
                'category' => 'feature',
                'categoryLabel' => 'v'.$note['version'],
                'summary' => $note['summary'],
                'imageUrl' => null,
                'linkUrl' => null,
                'linkLabel' => null,
                'publishedAt' => $note['publishedAt'],
                // Links go to github.com only, even with a custom feed.
                'url' => str_starts_with($note['url'] ?? '', 'https://github.com/') ? $note['url'] : 'https://github.com/'.PanelReleases::REPO.'/releases',
                'new' => false,
            ];
        }

        return $entries;
    }

    /**
     * The notes of the newest releases, as pages show them.
     *
     * @return list<array{version: string, url: string|null, publishedAt: string|null, intro: string|null, changes: list<string>, security: bool}>
     */
    public static function releaseNotes(int $limit = self::WHATS_NEW): array
    {
        return array_map(self::pageNote(...), array_slice(self::lastCheck()['notes'] ?? [], 0, $limit));
    }

    /**
     * What each version this install can move to would change. A step back
     * undoes the release it runs now, so that one is in here too.
     *
     * @param  Check|null  $check
     * @return list<array{version: string, url: string|null, publishedAt: string|null, intro: string|null, changes: list<string>, security: bool}>
     */
    private static function updateNotes(?array $check): array
    {
        $current = self::current();
        if ($check === null || $current === 'dev') {
            return [];
        }

        return array_map(self::pageNote(...), array_values(array_filter(
            $check['notes'],
            fn (array $note) => $note['version'] === $current || DaemonUpdates::newer($note['version'], $current),
        )));
    }

    /**
     * @param  Note  $note
     * @return array{version: string, url: string|null, publishedAt: string|null, intro: string|null, changes: list<string>, security: bool}
     */
    private static function pageNote(array $note): array
    {
        return [
            'version' => $note['version'],
            // Links go to github.com only, even with a custom feed.
            'url' => str_starts_with($note['url'] ?? '', 'https://github.com/') ? $note['url'] : null,
            'publishedAt' => $note['publishedAt'],
            'intro' => $note['intro'],
            'changes' => $note['changes'],
            'security' => $note['security'],
        ];
    }

    /** @return list<Note> */
    private static function validNotes(mixed $notes): array
    {
        $valid = [];
        foreach (is_array($notes) ? $notes : [] as $note) {
            if (! is_array($note) || ! self::validVersion($note['version'] ?? null)) {
                continue;
            }
            $valid[] = [
                'version' => $note['version'],
                'url' => is_string($note['url'] ?? null) ? $note['url'] : null,
                'publishedAt' => is_string($note['publishedAt'] ?? null) ? $note['publishedAt'] : null,
                'name' => is_string($note['name'] ?? null) && $note['name'] !== '' ? $note['name'] : null,
                'summary' => is_string($note['summary'] ?? null) ? $note['summary'] : '',
                ...ReleaseNotes::valid($note),
            ];
        }

        return $valid;
    }

    /**
     * @param  list<string>  $versions
     * @return array{upgrades: list<string>, rollback: string|null}
     */
    private static function choices(array $versions): array
    {
        $current = self::current();
        if ($current === 'dev') {
            return ['upgrades' => [], 'rollback' => null];
        }

        // The feed is newest first. Only offer a step back from a known release.
        $index = array_search($current, $versions, true);

        return [
            'upgrades' => array_values(array_filter($versions, fn (string $version) => DaemonUpdates::newer($version, $current))),
            'rollback' => $index === false ? null : ($versions[$index + 1] ?? null),
        ];
    }

    /** @return Release|null */
    public static function available(): ?array
    {
        $current = self::current();
        $release = self::lastCheck()['release'] ?? null;

        return $current !== 'dev' && $release !== null && DaemonUpdates::newer($release['version'], $current) ? $release : null;
    }

    /** @return array{version: string, current: string}|null */
    public static function notice(): ?array
    {
        $release = self::available();
        if ($release === null || PanelUpdate::query()->whereIn('status', [PanelUpdate::REQUESTED, PanelUpdate::RUNNING])->exists()) {
            return null;
        }

        return ['version' => $release['version'], 'current' => self::current()];
    }

    public static function updaterSeen(): bool
    {
        $seen = Cache::get(self::UPDATER_SEEN);

        return is_numeric($seen) && (int) $seen >= now()->subMinutes(5)->getTimestamp();
    }

    /** @throws RuntimeException */
    public static function request(Workspace $workspace, User $user, ?string $version = null, bool $confirmRollback = false, ?DateTimeInterface $runAt = null): PanelUpdate
    {
        return Cache::lock('panel-updates:request', 30)->get(
            fn () => self::createRequest($workspace, $user, $version, $confirmRollback, $runAt)
        ) ?: throw new RuntimeException(__('An update is already on its way.'));
    }

    private static function createRequest(Workspace $workspace, User $user, ?string $version, bool $confirmRollback, ?DateTimeInterface $runAt): PanelUpdate
    {
        self::expireStale();
        if (PanelUpdate::query()->whereIn('status', [PanelUpdate::REQUESTED, PanelUpdate::RUNNING])->exists()) {
            throw new RuntimeException(__('An update is already on its way.'));
        }
        if (! (bool) config('serveros.install.docker') || ! self::updaterSeen()) {
            throw new RuntimeException(__('The server isn’t running the updater, so this install can’t update from here yet.'));
        }
        $choices = self::choices(self::lastCheck()['versions'] ?? []);
        $version ??= $choices['upgrades'][0] ?? throw new RuntimeException(__('This install already runs the newest ServerOS.'));
        if ($version === $choices['rollback']) {
            if (! $confirmRollback) {
                throw new RuntimeException(__('Confirm the rollback first.'));
            }
        } elseif (! in_array($version, $choices['upgrades'], true)) {
            throw new RuntimeException(__('Choose an available version.'));
        }

        return PanelUpdate::query()->create([
            'version' => $version,
            'from_version' => self::current(),
            'workspace_id' => $workspace->id,
            'requested_by' => $user->id,
            'run_at' => $runAt,
        ]);
    }

    public static function cancel(PanelUpdate $update): bool
    {
        return PanelUpdate::query()->whereKey($update->id)
            ->where('status', PanelUpdate::REQUESTED)->whereNotNull('run_at')
            ->update(['status' => PanelUpdate::CANCELLED, 'finished_at' => now()]) === 1;
    }

    public static function claim(): ?PanelUpdate
    {
        Cache::forever(self::UPDATER_SEEN, now()->getTimestamp());
        self::expireStale();

        $update = PanelUpdate::query()->where('status', PanelUpdate::REQUESTED)
            ->where(fn ($query) => $query->whereNull('run_at')->orWhere('run_at', '<=', now()))
            ->oldest('id')->first();
        if ($update === null) {
            return null;
        }
        $claimed = PanelUpdate::query()->whereKey($update->id)->where('status', PanelUpdate::REQUESTED)
            ->update(['status' => PanelUpdate::RUNNING, 'started_at' => now(), 'updated_at' => now()]);

        if ($claimed !== 1) {
            return null;
        }
        if ($update->from_version !== self::current()) {
            self::failed($update, __('The panel changed version since this was asked for. Choose a version again.'));

            return null;
        }

        return $update->refresh();
    }

    public function finish(PanelUpdate $update): int
    {
        $running = self::current();
        if (! self::reached($update)) {
            self::failed($update, __('The panel came back on :running, not :version. The image for :version may not be out yet, so try again in a few minutes.', ['running' => $running, 'version' => $update->version]));

            return 0;
        }

        $update->update(['version' => $running, 'status' => PanelUpdate::DONE, 'error' => null, 'finished_at' => now()]);
        $workspace = $update->workspace;
        if ($workspace === null) {
            return 0;
        }

        Artisan::call('daemon:sync-releases');
        $sent = 0;
        foreach ($workspace->machines()->whereNotNull('uid')->whereNull('disconnected_at')->get() as $machine) {
            if (! $machine->isOnline() || MachinePolicies::for($machine)->updates === 'automatic' || DaemonUpdates::available($machine) === null) {
                continue;
            }
            try {
                $from = $machine->daemon_version;
                $release = $this->daemons->install($machine);
                Activity::record($workspace, 'machine.daemon_update', $machine->name, $machine, $update->requester, ['from' => $from, 'to' => $release->version]);
                $sent++;
            } catch (RuntimeException) {
                continue;
            }
        }
        Activity::system($workspace, 'panel.updated', 'ServerOS', meta: ['from' => $update->from_version, 'to' => $running, 'machines' => $sent]);

        return $sent;
    }

    /**
     * Whether the panel runs what the update asked for. Updaters from before
     * the version picker pull the latest image, so an update can land on a
     * release that came out after it was asked for. That is no failure, but
     * a rollback has to land on its exact version.
     */
    private static function reached(PanelUpdate $update): bool
    {
        $running = self::current();

        return $running === $update->version || (
            $running !== 'dev'
            && DaemonUpdates::newer($update->version, $update->from_version)
            && DaemonUpdates::newer($running, $update->version)
        );
    }

    public static function failed(PanelUpdate $update, string $error): void
    {
        $update->fail($error);
        self::recordFailure($update, $update->error);
    }

    private static function recordFailure(PanelUpdate $update, ?string $error): void
    {
        if ($update->workspace_id !== null) {
            Activity::system($update->workspace_id, 'panel.update_failed', 'ServerOS', meta: ['version' => $update->version, 'error' => $error]);
        }
    }

    public static function expireStale(): void
    {
        $stale = now()->subMinutes(self::STALE_MINUTES);
        self::expire(
            PanelUpdate::query()->where('status', PanelUpdate::REQUESTED)->whereRaw('COALESCE(run_at, created_at) < ?', [$stale]),
            __('The server didn’t pick the update up. Check the updater runs there with serveros-panel schedule.'),
        );
        self::expire(
            PanelUpdate::query()->where('status', PanelUpdate::RUNNING)->where('started_at', '<', $stale),
            __('The update didn’t finish. See /var/log/serveros-panel-update.log on the server.'),
        );
    }

    /** @param Builder<PanelUpdate> $stale */
    private static function expire(Builder $stale, string $error): void
    {
        $error = mb_substr($error, 0, 500);
        foreach ($stale->get() as $update) {
            $changed = (clone $stale)->whereKey($update->id)->update([
                'status' => PanelUpdate::FAILED,
                'error' => $error,
                'finished_at' => now(),
            ]);
            if ($changed === 1) {
                self::recordFailure($update, $error);
            }
        }
    }

    /** @return array<string, mixed> */
    public static function props(): array
    {
        self::expireStale();
        $check = self::lastCheck();
        $last = PanelUpdate::query()->with('requester')->latest('id')->first();
        // A failure says nothing once the panel runs that version anyway.
        if ($last?->status === PanelUpdate::FAILED && self::reached($last)) {
            $last = null;
        }

        return [
            ...self::choices($check['versions'] ?? []),
            'current' => self::current(),
            'docker' => (bool) config('serveros.install.docker'),
            'latest' => $check['release'] ?? null,
            'notes' => self::updateNotes($check),
            'available' => self::available() !== null,
            'checkedAt' => isset($check['checkedAt']) ? now()->setTimestamp($check['checkedAt'])->toIso8601String() : null,
            'reached' => $check['reached'] ?? true,
            'updater' => self::updaterSeen(),
            'update' => $last === null ? null : [
                'id' => $last->id,
                'version' => $last->version,
                'from' => $last->from_version,
                'status' => $last->status,
                'error' => $last->error,
                'by' => $last->requester?->name,
                'runAt' => $last->run_at?->toIso8601String(),
                'requestedAt' => $last->created_at->toIso8601String(),
                'finishedAt' => $last->finished_at?->toIso8601String(),
            ],
        ];
    }

    private static function validVersion(mixed $version): bool
    {
        return is_string($version) && strlen($version) <= 40 && preg_match('/^\d+\.\d+\.\d+(?:\.\d+)?$/D', $version) === 1;
    }

    /** @return list<Note>|false|null */
    private static function fetch(): array|false|null
    {
        $feed = (string) config('serveros.updates.feed_url');
        if (! filter_var($feed, FILTER_VALIDATE_URL)) {
            return [];
        }
        try {
            $response = Http::timeout(10)->connectTimeout(5)->acceptJson()
                ->withUserAgent('ServerOS/'.self::current())
                ->get($feed);
        } catch (ConnectionException) {
            return false;
        }
        if (! $response->successful()) {
            return $response->status() === 404 ? [] : false;
        }

        $data = $response->json();
        if (! is_array($data)) {
            return false;
        }
        // A custom feed can still return a single GitHub release.
        $releases = [];
        foreach (array_is_list($data) ? $data : [$data] as $item) {
            $tag = $item['tag_name'] ?? null;
            if (! is_string($tag) || ! empty($item['draft']) || ! empty($item['prerelease'])) {
                continue;
            }
            $version = str_starts_with($tag, 'v') ? substr($tag, 1) : $tag;
            if (! self::validVersion($version)) {
                continue;
            }
            $url = $item['html_url'] ?? null;
            $published = $item['published_at'] ?? null;
            $releases[$version] = [
                'version' => $version,
                'url' => is_string($url) && str_starts_with($url, 'https://') ? $url : null,
                'publishedAt' => is_string($published) ? $published : null,
                'name' => is_string($item['name'] ?? null) ? Str::limit(trim($item['name']), 120, '') : null,
                'summary' => is_string($item['body'] ?? null) ? ReleaseNotes::excerpt($item['body']) : '',
                ...ReleaseNotes::changes(is_string($item['body'] ?? null) ? $item['body'] : ''),
            ];
        }
        // A page of prereleases can push the last stable release out of view.
        if ($releases === [] && array_is_list($data)) {
            return null;
        }
        uksort($releases, fn (string $a, string $b): int => version_compare($b, $a));

        return array_values($releases);
    }
}
