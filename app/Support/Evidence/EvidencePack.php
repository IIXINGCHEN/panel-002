<?php

namespace App\Support\Evidence;

use App\Enums\WorkspaceRole;
use App\Models\AccessReview;
use App\Models\Activity;
use App\Models\Backup;
use App\Models\MachineSshAccess;
use App\Models\MachineVulnerability;
use App\Models\McpToken;
use App\Models\PastBackup;
use App\Models\User;
use App\Models\Workspace;
use App\Sso\Models\SsoIdentity;
use App\Sso\Models\WorkspaceSsoConnection;
use App\Support\Activity\ActivityLine;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use ZipArchive;

/**
 * Evidence for a SOC 2 or ISO 27001 audit, from what ServerOS already records: how fast security
 * fixes went on, who can reach the workspace and its machines (and the reviews of that), every
 * change and deploy, and the backups and restores. A summary to read, and the rows behind it as
 * CSV, in one ZIP with a manifest of SHA-256 hashes so a file changed later shows.
 */
final class EvidencePack
{
    public const array FRAMEWORKS = ['soc2' => 'SOC 2', 'iso27001' => 'ISO 27001'];

    /** How many days a fix may take, by severity, until the workspace sets its own. */
    public const array TARGET_DAYS = ['critical' => 14, 'high' => 30, 'medium' => 90, 'low' => 180];

    private const array SEVERITIES = ['critical', 'high', 'medium', 'low', 'unknown'];

    private const array DEPLOYS = ['service.deploy', 'service.deploy_done', 'service.deploy_failed', 'service.rollback'];

    /** @var array<string, int> the targets this pack measures against, by severity */
    public readonly array $targets;

    public function __construct(
        public readonly Workspace $workspace,
        public readonly CarbonImmutable $from,
        public readonly CarbonImmutable $to,
    ) {
        $this->targets = self::targetsFor($workspace);
    }

    /** @return array<string, int> */
    public static function targetsFor(Workspace $workspace): array
    {
        return array_map(intval(...), array_replace(self::TARGET_DAYS, array_intersect_key($workspace->fix_targets ?? [], self::TARGET_DAYS)));
    }

    /** The last :days days, ending now. */
    public static function lastDays(Workspace $workspace, int $days): self
    {
        $to = CarbonImmutable::now();

        return new self($workspace, $to->subDays($days)->startOfDay(), $to);
    }

    /** The first day a pack can cover: the record is kept for a year. */
    public static function earliest(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->subDays(Activity::KEEP_DAYS)->startOfDay();
    }

    /**
     * From the start of one day to the end of another, in UTC like the times in the pack. Days before
     * the record starts or after today come back to the nearest one that has something in it.
     */
    public static function between(Workspace $workspace, string $from, string $to): self
    {
        $now = CarbonImmutable::now('UTC');
        $days = [CarbonImmutable::parse($from, 'UTC')->startOfDay(), CarbonImmutable::parse($to, 'UTC')->startOfDay()];
        sort($days);
        $clamp = fn (CarbonImmutable $day) => $day->max(self::earliest())->min($now->startOfDay());

        return new self($workspace, $clamp($days[0]), $clamp($days[1])->endOfDay()->min($now));
    }

    /**
     * The numbers the Evidence page shows, and the summary leads with.
     *
     * @return array{patches: array{fixed: int, open: int, overdue: int, onTarget: int|null, updates: int, severities: list<array{severity: string, target: int|null, fixed: int, median: float|null, onTarget: int|null, open: int, overdue: int}>}, access: array{members: int, twoFactor: int, sso: int, keys: int, ssh: int, changes: int, reviews: int, lastReview: array{at: string, by: string, kept: int, removed: int}|null}, changes: array{total: int, byPeople: int, deploys: int, deploysFailed: int}, backups: array{runs: int, failed: int, restores: int, restoresFailed: int, covered: int, machines: int}}
     */
    public function summary(): array
    {
        $fixed = collect($this->fixedRows());
        $open = collect($this->openRows());
        $severities = [];
        foreach (self::SEVERITIES as $severity) {
            $done = $fixed->where('severity', $severity);
            $waiting = $open->where('severity', $severity);
            if ($done->isEmpty() && $waiting->isEmpty()) {
                continue;
            }
            $target = $this->targets[$severity] ?? null;
            $severities[] = [
                'severity' => $severity,
                'target' => $target,
                'fixed' => $done->count(),
                'median' => $done->isEmpty() ? null : round((float) $done->median('days'), 1),
                'onTarget' => $target === null || $done->isEmpty() ? null : (int) round(100 * $done->filter(fn (array $r) => $r['days'] <= $target)->count() / $done->count()),
                'open' => $waiting->count(),
                'overdue' => $waiting->where('overdue', true)->count(),
            ];
        }

        $timed = $fixed->filter(fn (array $r) => isset($this->targets[$r['severity']]));
        $access = $this->accessItems();
        $members = array_values(array_filter($access, fn (array $i) => $i['kind'] === 'member'));
        $review = $this->reviews()->first();
        $machines = $this->workspace->machines()->count();

        return [
            'patches' => [
                'fixed' => $fixed->count(),
                'open' => $open->count(),
                'overdue' => $open->where('overdue', true)->count(),
                'onTarget' => $timed->isEmpty() ? null : (int) floor(100 * $timed->filter(fn (array $r) => $r['days'] <= $this->targets[$r['severity']])->count() / $timed->count()),
                'updates' => $this->activity()->where('action', 'machine.update_done')->count(),
                'severities' => $severities,
            ],
            'access' => [
                'members' => count($members),
                'twoFactor' => count(array_filter($members, fn (array $m) => $m['twoFactor'] === true)),
                'sso' => count(array_filter($members, fn (array $m) => $m['sso'] === true)),
                'keys' => count(array_filter($access, fn (array $i) => $i['kind'] === 'key')),
                'ssh' => count(array_filter($access, fn (array $i) => $i['kind'] === 'ssh')),
                'changes' => $this->activity()->where(fn (Builder $q) => $q->where('action', 'like', 'member.%')->orWhere('action', 'like', 'role.%'))->count(),
                'reviews' => $this->reviews()->count(),
                'lastReview' => $review === null ? null : [
                    'at' => $review->created_at->toIso8601String(),
                    'by' => $review->reviewer_name,
                    'kept' => $review->kept,
                    'removed' => $review->removed,
                ],
            ],
            'changes' => [
                'total' => $this->activity()->count(),
                'byPeople' => $this->activity()->where(fn (Builder $q) => $q->whereNotNull('user_id')->orWhereNotNull('actor_name'))->count(),
                'deploys' => $this->activity()->where('action', 'service.deploy_done')->count(),
                'deploysFailed' => $this->activity()->where('action', 'service.deploy_failed')->count(),
            ],
            'backups' => [
                'runs' => $this->backups()->where('state', 'succeeded')->count() + $this->pastBackups()->where('state', 'succeeded')->count(),
                'failed' => $this->backups()->where('state', 'failed')->count() + $this->pastBackups()->where('state', 'failed')->count(),
                'restores' => $this->activity()->where('action', 'backup.restore_done')->count(),
                'restoresFailed' => $this->activity()->where('action', 'backup.restore_failed')->count(),
                'covered' => $this->backups()->where('state', 'succeeded')->distinct()->count('machine_id'),
                'machines' => $machines,
            ],
        ];
    }

    /**
     * Who and what can reach the workspace now: its members, its API and MCP keys, and anyone's SSH
     * access on its machines. What an access review goes through.
     *
     * @return list<array{key: string, kind: string, name: string, detail: string|null, since: string|null, lastUsed: string|null, twoFactor: bool|null, sso: bool|null}>
     */
    public function accessItems(): array
    {
        $workspace = $this->workspace;
        $custom = $workspace->customRoles()->pluck('name', 'id');
        $connections = WorkspaceSsoConnection::query()->where('workspace_id', $workspace->id)->pluck('id');
        $sso = $connections->isEmpty() ? collect() : SsoIdentity::query()->whereIn('connection_id', $connections)->pluck('user_id')->flip();
        $signedIn = Activity::query()->where('workspace_id', $workspace->id)->where('action', 'sign_in')
            ->groupBy('user_id')->select('user_id', DB::raw('max(created_at) as at'))->pluck('at', 'user_id');
        $visited = DB::table('workspace_visits')->where('workspace_id', $workspace->id)
            ->groupBy('user_id')->select('user_id', DB::raw('max(day) as day'))->pluck('day', 'user_id');

        $items = [];
        foreach ($workspace->members()->orderBy('name')->get() as $member) {
            /** @var User $member */
            $pivot = $member->getRelation('pivot');
            $customId = $pivot->getAttribute('custom_role_id');
            $role = $customId !== null && isset($custom[$customId])
                ? (string) $custom[$customId]
                : (WorkspaceRole::tryFrom((string) $pivot->getAttribute('role'))?->label() ?? (string) $pivot->getAttribute('role'));
            $last = $signedIn[$member->id] ?? $visited[$member->id] ?? null;
            if ($member->isServiceAccount()) {
                $items[] = [
                    'key' => "service:{$member->id}",
                    'kind' => 'service',
                    'name' => $member->name,
                    'detail' => "Service account, {$role}",
                    'since' => self::date($pivot->getAttribute('created_at')),
                    'lastUsed' => null,
                    'twoFactor' => null,
                    'sso' => null,
                ];

                continue;
            }
            $items[] = [
                'key' => "member:{$member->id}",
                'kind' => 'member',
                'name' => "{$member->name} <{$member->email}>",
                'detail' => $role,
                'since' => self::date($pivot->getAttribute('created_at')),
                'lastUsed' => self::date($last),
                'twoFactor' => $member->two_factor_confirmed_at !== null,
                'sso' => $sso->has($member->id),
            ];
        }

        $keys = McpToken::query()->where('workspace_id', $workspace->id)->whereNull('revoked_at')
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->with('user:id,name')->orderBy('name')->get();
        foreach ($keys as $key) {
            $items[] = [
                'key' => "key:{$key->id}",
                'kind' => 'key',
                'name' => $key->name,
                'detail' => implode(', ', array_filter([
                    $key->audience === McpToken::API ? 'API key' : 'MCP key',
                    $key->user->name ?? null,
                    $key->scopes === [] ? null : implode(' ', $key->scopes),
                ])),
                'since' => self::date($key->created_at),
                'lastUsed' => self::date($key->last_used_at),
                'twoFactor' => null,
                'sso' => null,
            ];
        }

        $ssh = MachineSshAccess::query()->where('workspace_id', $workspace->id)->where('state', 'active')
            ->with('machine:id,name')->orderBy('added_at')->get();
        foreach ($ssh as $access) {
            $items[] = [
                'key' => "ssh:{$access->id}",
                'kind' => 'ssh',
                'name' => trim(($access->name ?? $access->email ?? $access->login).' on '.($access->machine->name ?? '')),
                'detail' => 'as '.$access->login.($access->expires_at !== null ? ', until '.$access->expires_at->toDateString() : ''),
                'since' => self::date($access->added_at),
                'lastUsed' => null,
                'twoFactor' => null,
                'sso' => null,
            ];
        }

        return $items;
    }

    /** @return Collection<int, AccessReview> */
    public function reviews(): Collection
    {
        return AccessReview::query()->where('workspace_id', $this->workspace->id)
            ->whereBetween('created_at', [$this->from, $this->to])
            ->latest('id')->get();
    }

    /**
     * Writes the pack and gives back where: a ZIP in the system's temporary folder, for the caller
     * to send and then delete.
     */
    public function zip(string $framework, ?User $by = null): string
    {
        if (! isset(self::FRAMEWORKS[$framework])) {
            throw new RuntimeException('Unknown framework.');
        }
        $path = tempnam(sys_get_temp_dir(), 'evidence');
        if ($path === false) {
            throw new RuntimeException('Couldn’t make the pack.');
        }

        $files = [
            'patches.csv' => $this->csv(['Machine', 'CVE', 'Severity', 'Found (UTC)', 'Fixed (UTC)', 'Days open', 'Target days', 'On target', 'Known exploited'], array_map(fn (array $r) => [
                $r['machine'], $r['cve'], $r['severity'], $r['found'], $r['fixed'], $r['days'], $r['target'] ?? '', $r['target'] === null ? '' : ($r['days'] <= $r['target'] ? 'yes' : 'no'), $r['exploited'] ? 'yes' : '',
            ], $this->fixedRows())),
            'open-vulnerabilities.csv' => $this->csv(['Machine', 'CVE', 'Severity', 'Found (UTC)', 'Days open', 'Target days', 'Overdue'], array_map(fn (array $r) => [
                $r['machine'], $r['cve'], $r['severity'], $r['found'], $r['days'], $r['target'] ?? '', $r['overdue'] ? 'yes' : 'no',
            ], $this->openRows())),
            'access.csv' => $this->csv(['Kind', 'Who or what', 'Role or detail', 'Since', 'Last used', 'Two-factor', 'Single sign-on'], array_map(fn (array $i) => [
                match ($i['kind']) {
                    'member' => 'Member', 'service' => 'Service account', 'key' => 'Key', default => 'SSH access'
                }, $i['name'], $i['detail'] ?? '', $i['since'] ?? '', $i['lastUsed'] ?? '', self::yes($i['twoFactor']), self::yes($i['sso']),
            ], $this->accessItems())),
            'access-reviews.csv' => $this->csv(['Reviewed (UTC)', 'Reviewer', 'Kind', 'Who or what', 'Role or detail', 'Decision', 'Note'], $this->reviews()->flatMap(fn (AccessReview $review) => array_map(fn (array $i) => [
                $review->created_at->utc()->format('Y-m-d H:i'), $review->reviewer_name, $i['kind'], $i['name'], $i['detail'] ?? '', $i['decision'], $i['note'] ?? '',
            ], $review->items))->all()),
            'changes.csv' => $this->activityCsv($this->activity()),
            'deploys.csv' => $this->activityCsv($this->activity()->whereIn('action', self::DEPLOYS)),
            'sign-ins.csv' => $this->csv(['Time (UTC)', 'Who', 'Email', 'How', 'Two-factor', 'Country', 'IP address'], $this->activity()->where('action', 'sign_in')->with('user:id,name,email')->orderBy('id')->get()->map(fn (Activity $a) => [
                $a->created_at->utc()->format('Y-m-d H:i:s'), $a->user->name ?? $a->actor_name ?? '', $a->user->email ?? $a->actor_email ?? '',
                (string) ($a->meta['method'] ?? ''), ($a->meta['two_factor'] ?? false) ? 'yes' : 'no', (string) ($a->meta['country'] ?? ''), (string) $a->ip,
            ])->all()),
            'backups.csv' => $this->csv(['Time (UTC)', 'Machine', 'Service', 'What', 'Started by', 'Result', 'Finished (UTC)', 'Size (bytes)', 'Error'], $this->backupRows()),
        ];
        $files = ['summary.html' => $this->html($framework, $by), ...$files];

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Couldn’t make the pack.');
        }
        $manifest = [];
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
            $manifest[] = ['file' => $name, 'bytes' => strlen($content), 'sha256' => hash('sha256', $content)];
        }
        $zip->addFromString('manifest.json', (string) json_encode([
            'workspace' => $this->workspace->name,
            'framework' => self::FRAMEWORKS[$framework],
            'from' => $this->from->utc()->toIso8601String(),
            'to' => $this->to->utc()->toIso8601String(),
            'generated_at' => now()->utc()->toIso8601String(),
            'generated_by' => $by?->name,
            'fix_targets_days' => $this->targets,
            'files' => $manifest,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $zip->close();

        return $path;
    }

    /** @return Builder<Activity> */
    private function activity(): Builder
    {
        return Activity::query()->where('workspace_id', $this->workspace->id)
            ->whereBetween('created_at', [$this->from, $this->to]);
    }

    /** @return Builder<Backup> */
    private function backups(): Builder
    {
        return Backup::query()->whereIn('machine_id', $this->workspace->machines()->select('id'))
            ->whereBetween('created_at', [$this->from, $this->to]);
    }

    /**
     * Backups of machines that were in the workspace then and aren't now.
     *
     * @return Builder<PastBackup>
     */
    private function pastBackups(): Builder
    {
        return PastBackup::query()->where('workspace_id', $this->workspace->id)
            ->whereNotIn('machine_id', $this->workspace->machines()->select('id'))
            ->whereBetween('created_at', [$this->from, $this->to]);
    }

    /**
     * Every CVE fixed in the period, from the record: when it was found, when it went, how long.
     *
     * @return list<array{machine: string, cve: string, severity: string, found: string, fixed: string, days: float, target: int|null, exploited: bool}>
     */
    private function fixedRows(): array
    {
        $rows = [];
        foreach ($this->activity()->where('action', 'machine.cves_fixed')->orderBy('id')->get() as $entry) {
            foreach ((array) ($entry->meta['cves'] ?? []) as $cve) {
                if (! is_array($cve) || ! is_string($cve['cve'] ?? null)) {
                    continue;
                }
                $severity = in_array($cve['severity'] ?? null, self::SEVERITIES, true) ? $cve['severity'] : 'unknown';
                $rows[] = [
                    'machine' => $entry->machine_name ?? '',
                    'cve' => $cve['cve'],
                    'severity' => $severity,
                    'found' => is_string($cve['found'] ?? null) ? CarbonImmutable::parse($cve['found'])->utc()->format('Y-m-d H:i') : '',
                    'fixed' => $entry->created_at->utc()->format('Y-m-d H:i'),
                    'days' => (float) ($cve['days'] ?? 0),
                    'target' => $this->targets[$severity] ?? null,
                    'exploited' => (bool) ($cve['exploited'] ?? false),
                ];
            }
        }

        return $rows;
    }

    /**
     * What was still waiting on a fix when the period ended, and whether it was past its target by then.
     *
     * @return list<array{machine: string, cve: string, severity: string, found: string, days: float, target: int|null, overdue: bool}>
     */
    private function openRows(): array
    {
        return array_values(MachineVulnerability::query()
            ->where('detected_at', '<=', $this->to)
            ->where(fn (Builder $q) => $q->whereNull('resolved_at')->orWhere('resolved_at', '>', $this->to))
            ->whereIn('machine_id', $this->workspace->machines()->select('id'))
            ->with(['vulnerability:id,cve,severity', 'machine:id,name'])
            ->orderBy('detected_at')->get()
            ->map(function (MachineVulnerability $f) {
                $severity = in_array($f->vulnerability->severity, self::SEVERITIES, true) ? $f->vulnerability->severity : 'unknown';
                $days = round($f->detected_at->diffInHours($this->to) / 24, 1);
                $target = $this->targets[$severity] ?? null;

                return [
                    'machine' => $f->machine->name,
                    'cve' => $f->vulnerability->cve,
                    'severity' => $severity,
                    'found' => $f->detected_at->utc()->format('Y-m-d H:i'),
                    'days' => $days,
                    'target' => $target,
                    'overdue' => $target !== null && $days > $target,
                ];
            })->all());
    }

    /** @return list<list<string|int|float|null>> */
    private function backupRows(): array
    {
        $backups = $this->backups()->with('machine:id,name')->orderBy('id')->get()->toBase()
            ->concat($this->pastBackups()->orderBy('id')->get());
        $rows = $backups->map(fn (Backup|PastBackup $b) => [
            $b->created_at?->utc()->format('Y-m-d H:i:s'), $b instanceof PastBackup ? $b->machine_name : $b->machine->name, $b->service_name, 'Backup',
            match ($b->trigger) {
                'schedule', 'scheduled' => 'Schedule', 'pre-deploy' => 'Before a deploy', 'pre-restore' => 'Before a restore', 'workflow' => 'A workflow', default => 'A person'
            },
            $b->state, $b->finished_at?->utc()->format('Y-m-d H:i:s'), $b->bytes, $b->error,
        ])->all();

        $restores = $this->activity()->whereIn('action', ['backup.restore', 'backup.restore_done', 'backup.restore_failed'])->orderBy('id')->get()->map(fn (Activity $a) => [
            $a->created_at->utc()->format('Y-m-d H:i:s'), $a->machine_name ?? '', (string) $a->subject, 'Restore',
            $a->action === 'backup.restore' ? ($a->actor_name ?? 'A person') : 'ServerOS',
            match ($a->action) {
                'backup.restore' => 'started', 'backup.restore_done' => 'succeeded', default => 'failed'
            },
            $a->action === 'backup.restore' ? null : $a->created_at->utc()->format('Y-m-d H:i:s'), null, is_string($a->meta['error'] ?? null) ? $a->meta['error'] : null,
        ])->all();

        $all = [...$rows, ...$restores];
        usort($all, fn (array $a, array $b) => strcmp((string) $a[0], (string) $b[0]));

        return $all;
    }

    /** @param  Builder<Activity>  $query */
    private function activityCsv(Builder $query): string
    {
        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            throw new RuntimeException('Couldn’t make the pack.');
        }
        fputcsv($out, ['Time (UTC)', 'Who', 'Email', 'Source', 'Action', 'What happened', 'Machine', 'Details', 'IP address', 'User agent', 'Request ID'], escape: '');
        $query->with(['user:id,name,email', 'machine:id,name'])->chunkById(500, function (Collection $chunk) use ($out) {
            foreach ($chunk as $a) {
                /** @var Activity $a */
                $line = ActivityLine::describe($a, true);
                fputcsv($out, array_map(self::cell(...), [
                    $a->created_at->utc()->format('Y-m-d H:i:s'),
                    ActivityLine::actor($a)['name'] ?? 'ServerOS',
                    $a->user->email ?? $a->actor_email ?? '',
                    $a->source ?? '',
                    $a->action,
                    ActivityLine::sentence($a, $line),
                    $a->machine->name ?? $a->machine_name ?? '',
                    $line['detail'] ?? '',
                    $a->ip ?? '',
                    $a->user_agent ?? '',
                    $a->request_id ?? '',
                ]), escape: '');
            }
        });
        rewind($out);

        return (string) stream_get_contents($out);
    }

    /**
     * @param  list<string>  $head
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function csv(array $head, array $rows): string
    {
        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            throw new RuntimeException('Couldn’t make the pack.');
        }
        fputcsv($out, $head, escape: '');
        foreach ($rows as $row) {
            fputcsv($out, array_map(self::cell(...), $row), escape: '');
        }
        rewind($out);

        return (string) stream_get_contents($out);
    }

    private function html(string $framework, ?User $by): string
    {
        return view('evidence.summary', [
            'workspace' => $this->workspace,
            'framework' => $framework,
            'frameworkLabel' => self::FRAMEWORKS[$framework],
            'controls' => EvidenceControls::for($framework),
            'from' => $this->from,
            'to' => $this->to,
            'by' => $by,
            'summary' => $this->summary(),
            'targets' => $this->targets,
        ])->render();
    }

    /** A cell a spreadsheet won't run as a formula. */
    private static function cell(mixed $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }

    private static function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return CarbonImmutable::parse((string) $value)->utc()->format('Y-m-d');
    }

    private static function yes(?bool $value): string
    {
        return $value === null ? '' : ($value ? 'yes' : 'no');
    }
}
