<?php

namespace App\Support\Machines;

use App\Models\DaemonJob;
use App\Models\IntegrationDnsRecord;
use App\Models\Machine;
use App\Models\ProjectNode;
use App\Support\DaemonJobQueue;
use App\Support\Deploys\ServiceLabels;
use App\Support\Health\WorkspaceHealth;
use App\Support\Integrations\Cloudflare\CloudflareDns;

/**
 * Whether a whole machine can be copied onto another, checked before
 * anything is touched: the same OS release and architecture, a fresh
 * destination with room for everything, daemons that know the clone jobs,
 * and neither machine in another move. When it can't, the reasons say why
 * a move would take only the apps. Read-only; it sends nothing.
 */
final class MachineCloneCheck
{
    /** The destination needs this much more room than the source uses. */
    public const float HEADROOM = 1.1;

    /** Where the destination's receiver keeps the copy until it's put in place. */
    private const string STAGING = '/var/lib/serveros/clone';

    public function __construct(private readonly DaemonJobQueue $queue) {}

    /**
     * @return array{ready: bool, blocking: list<string>, warnings: list<string>}
     */
    public function run(Machine $from, Machine $to): array
    {
        $blocking = [];
        foreach ([$from, $to] as $machine) {
            if (($reason = $this->queue->unavailableReason($machine)) !== null) {
                $blocking[] = self::say($reason[0], $reason[1]);
            }
            if (! DaemonJobQueue::canCloneMachine($machine)) {
                $blocking[] = self::say(':machine’s daemon is too old to copy a whole machine. It updates itself, or run “sudo serverosd update” on it.', ['machine' => $machine->name]);
            }
        }

        [$os, $other] = [self::os($from), self::os($to)];
        if ($os === null || $other === null) {
            $blocking[] = self::say('ServerOS doesn’t know which OS :machine runs yet. Check again once it has reported in.', ['machine' => ($os === null ? $from : $to)->name]);
        } elseif ($os !== $other) {
            $blocking[] = self::say(':from runs :os and :to runs :other. A whole machine moves only to one with the same OS release and architecture.', [
                'from' => $from->name, 'os' => implode(' ', $os), 'to' => $to->name, 'other' => implode(' ', $other),
            ]);
        }

        if (($found = self::setUp($to)) !== null) {
            $blocking[] = $found;
        }

        [$used, $free] = [self::used($from), self::free($to)];
        if ($used === null || $free === null) {
            $blocking[] = self::say('ServerOS doesn’t know how much disk :machine has yet. Check again once it has reported in.', ['machine' => ($used === null ? $from : $to)->name]);
        } elseif ($free < (int) ceil($used * self::HEADROOM)) {
            $blocking[] = self::say(':to has :free free, and everything on :from takes :used. Pick a machine with more disk.', [
                'to' => $to->name, 'free' => WorkspaceHealth::bytes($free), 'from' => $from->name, 'used' => WorkspaceHealth::bytes($used),
            ]);
        }

        if (blank($to->ip_address)) {
            $blocking[] = self::say('ServerOS doesn’t know :to’s address, so :from can’t send it data.', ['to' => $to->name, 'from' => $from->name]);
        }
        if (($busy = MachineMoves::busy($from, $to)) !== null) {
            $blocking[] = $busy;
        }

        $warnings = [
            self::say(':to takes :from’s users, SSH keys and firewall rules, and keeps its own kernel, network settings and hostname.', ['to' => $to->name, 'from' => $from->name]),
            self::say('After the switch-over, :from is the new machine: its apps, monitors, backups and settings stay as they are, with :to’s address. The old machine is kept as “:old”, stopped, for you to remove.', [
                'from' => $from->name, 'to' => $to->name, 'old' => self::oldName($from),
            ]),
            ...self::domainWarnings($from, (string) $to->ip_address),
        ];

        return [
            'ready' => $blocking === [],
            'blocking' => array_values(array_unique($blocking)),
            'warnings' => $warnings,
        ];
    }

    /** What the source's row is called once it's the old machine: a name, so the same in every language. */
    public static function oldName(Machine $from): string
    {
        return $from->name.' (old)';
    }

    /**
     * The domains the source serves, and how each follows it: through its
     * Cloudflare Tunnel (no change), records ServerOS keeps in a connected
     * Cloudflare account (pointed for the person), or by hand.
     *
     * @return array{tunnel: bool, cloudflare: list<string>, manual: list<string>}
     */
    public static function domains(Machine $from): array
    {
        $served = [];
        foreach (MachineFile::apps($from) as $app) {
            $served = [...$served, ...$app['domains']];
        }
        foreach ($from->traffic_sites['sites'] ?? [] as $site) {
            $served = [...$served, ...array_values(array_filter((array) ($site['names'] ?? []), 'is_string'))];
        }
        $served = array_values(array_unique(array_filter(array_map(fn (string $d) => strtolower(trim($d)), $served), self::isHostname(...))));

        $accounts = app(CloudflareDns::class)->accounts($from->workspace_id)->pluck('id');
        $cloudflare = $accounts->isEmpty() ? [] : array_values(array_unique(IntegrationDnsRecord::query()->where('machine_id', $from->id)
            ->whereIn('integration_id', $accounts)->orderBy('hostname')->pluck('hostname')->map(fn ($h) => strtolower((string) $h))->all()));
        $tunnel = CloudflareTunnel::active($from);

        return [
            'tunnel' => $tunnel,
            'cloudflare' => $tunnel ? [] : $cloudflare,
            'manual' => $tunnel ? [] : array_values(array_diff($served, $cloudflare)),
        ];
    }

    /** @return list<string> */
    private static function domainWarnings(Machine $from, string $address): array
    {
        $domains = self::domains($from);
        $list = fn (array $names) => implode(', ', array_slice($names, 0, 5)).(count($names) > 5 ? ', …' : '');
        if ($domains['tunnel']) {
            return [self::say('Traffic keeps going through :from’s Cloudflare Tunnel, which moves with everything else, so DNS needs no change.', ['from' => $from->name])];
        }

        return array_values(array_filter([
            $domains['cloudflare'] === [] ? null : self::say('ServerOS points :domains at :address in your Cloudflare account once it has switched over.', ['domains' => $list($domains['cloudflare']), 'address' => $address]),
            $domains['manual'] === [] ? null : self::say('Point :domains at :address once it has switched over.', ['domains' => $list($domains['manual']), 'address' => $address]),
        ]));
    }

    private static function isHostname(string $name): bool
    {
        return str_contains($name, '.') && filter_var($name, FILTER_VALIDATE_IP) === false
            && preg_match('/^(\*\.)?[a-z0-9-]+(\.[a-z0-9-]+)+$/', $name) === 1;
    }

    /**
     * Why the destination isn't fresh: containers, services someone set up
     * (a web server, a database, their own units), or apps ServerOS deployed.
     * The base system's own services (a cloud's guest agent, Docker with
     * nothing in it) don't count.
     */
    private static function setUp(Machine $to): ?string
    {
        if (! is_array($to->inventory['services'] ?? null)) {
            return self::say('ServerOS doesn’t know what :to runs yet. Check again once it has reported in.', ['to' => $to->name]);
        }
        $names = [];
        foreach ($to->inventory['services'] as $service) {
            if (! is_array($service) || ! is_string($service['key'] ?? null)) {
                continue;
            }
            $container = str_starts_with($service['key'], 'docker:');
            // A unit of someone's own counts while it runs: a stopped one-shot
            // the provider's image put there (a network hook) isn't in use.
            $own = ($service['details']['origin'] ?? null) === 'user-created unit' && ($service['status'] ?? null) === 'running';
            if ($container || $own || ($service['kind'] ?? 'other') !== 'other') {
                $names[] = ServiceLabels::display($to, $service);
            }
        }
        // The latest scan says what's there now: an app deployed and removed
        // since doesn't count, one deployed after the scan does until the next.
        $scanned = $to->inventory_scanned_at;
        $deployed = DaemonJob::query()->where('machine_id', $to->id)->where('kind', 'deploy')->where('state', 'succeeded')
            ->when($scanned !== null, fn ($q) => $q->where(fn ($q) => $q->where('finished_at', '>=', $scanned)
                ->orWhere(fn ($q) => $q->whereNull('finished_at')->where('updated_at', '>=', $scanned))))
            ->exists()
            || ProjectNode::query()->where('machine_id', $to->id)->exists();
        if ($names === [] && ! $deployed) {
            return null;
        }

        return $names === []
            ? self::say('ServerOS has deployed apps on :to. A whole machine moves only to a fresh one, as everything on it is replaced.', ['to' => $to->name])
            : self::say(':to already runs :list. A whole machine moves only to a fresh one, as everything on it is replaced.', [
                'to' => $to->name, 'list' => implode(', ', array_slice(array_values(array_unique($names)), 0, 5)).(count($names) > 5 ? ', …' : ''),
            ]);
    }

    /** @return array{0: string, 1: string, 2: string}|null the OS id, its version and the architecture */
    public static function os(Machine $machine): ?array
    {
        $facts = $machine->facts ?? [];
        $id = $facts['os'] ?? null;
        $version = $facts['os_version'] ?? null;
        $arch = $facts['arch'] ?? null;

        return is_string($id) && $id !== '' && is_string($version) && $version !== '' && is_string($arch) && $arch !== ''
            ? [strtolower($id), $version, strtolower($arch)] : null;
    }

    /**
     * What the copy takes: the used bytes of every real filesystem on the
     * machine, a data disk under /mnt or /media too, as all of them come
     * along. `disks` has one entry per local filesystem and leaves out
     * network, FUSE and pseudo mounts, which the copy leaves out as well;
     * a separate /boot stays behind with the destination's own kernel.
     */
    public static function used(Machine $machine): ?int
    {
        $disks = $machine->disks ?? [];
        if ($disks === []) {
            return null;
        }

        return (int) array_sum(array_map(fn (array $d) => preg_match('#^/boot(/|$)#', $d['mount']) === 1 ? 0 : $d['used'], $disks));
    }

    /**
     * The room for the copy on the destination: what's free on the
     * filesystem that holds its staging folder, where everything lands,
     * whichever filesystems it came from. Other disks there don't count.
     */
    public static function free(Machine $machine): ?int
    {
        $holding = null;
        foreach ($machine->disks ?? [] as $disk) {
            $mount = rtrim($disk['mount'], '/');
            if (($mount === '' || str_starts_with(self::STAGING.'/', $mount.'/'))
                && ($holding === null || strlen($disk['mount']) > strlen($holding['mount']))) {
                $holding = $disk;
            }
        }

        return $holding === null ? null : max(0, $holding['total'] - $holding['used']);
    }

    /** @param  array<string, string>  $replace */
    private static function say(string $text, array $replace = []): string
    {
        $line = __($text, $replace);

        return is_string($line) ? $line : $text;
    }
}
