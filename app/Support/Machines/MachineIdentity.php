<?php

namespace App\Support\Machines;

use App\Events\MachinesSwapped;
use App\Models\DaemonEnrolment;
use App\Models\DaemonJob;
use App\Models\IntegrationServer;
use App\Models\Machine;
use App\Support\Health\BackupWatcher;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Swaps the hardware two machine rows describe, for a move that copied a
 * whole machine onto another: the source's row (its name, apps, deploys,
 * monitors, backups, status page, tags, settings and history) then
 * describes the new hardware, and the destination's row the old one.
 *
 * What a row says about its hardware and the daemon on it goes with the
 * hardware: the daemon's identity (uid and certificate serial, which the
 * gateway's hello looks a row up by), its address and provider, what the
 * daemon reports about itself, the readings it takes and whether it's
 * connected. What a row says about the machine's role stays: its name,
 * environment, settings, what it runs (the services moved with the files,
 * under the same container ids, and a rescan follows), its OS packages
 * (copied too) and its history.
 */
final class MachineIdentity
{
    /**
     * Columns that describe the hardware and its daemon, swapped. Every
     * other column stays with its row. Column by column:
     *
     *  uid, certificate_serial   the daemon's identity (/etc/serveros, not copied)
     *  ip_address, provider(_manual), region(_manual), tier   where the hardware is
     *  daemon_version, deploy_secrets(_path)   what its daemon is and said it can do
     *  facts                    what the daemon reports about the hardware
     *  disks, disk_percent, memory_used_mb, cpu_percent, load_*, processes,
     *  net_*, telemetry_ts, other_processes   its latest readings
     *  last_seen_at, connected_at, disconnected_at   whether its daemon is connected
     *  reboot_required, restarts   the kernel it booted and what still runs old files
     *
     * Staying: id, workspace_id, name, environment, created_at; the role's
     * settings (machine_policy_id, backup_*, disk_clean_*, app_settings, service_labels,
     * service_icons, hidden_services, icon_path, log_muted_services,
     * log_ip_masking, log_skip, maintenance_*, protected_services, hosted_by,
     * last_backup_at); what runs there, which moved with the files
     * (inventory, inventory_scanned_at, services_count, service_stats,
     * rescan_wanted_at, proxy, tunnel, traffic, traffic_sites); its OS
     * packages, copied too (updates_*, security_updates_count,
     * held_packages, os_release, vulns_scanned_at). alert_state is split:
     * its services' and backups' alerts stay, the hardware's (offline, disk,
     * memory) go.
     *
     * @var list<string>
     */
    public const array HARDWARE = [
        'uid', 'certificate_serial', 'ip_address', 'provider', 'provider_manual', 'region', 'region_manual', 'tier',
        'daemon_version', 'deploy_secrets', 'deploy_secrets_path', 'facts',
        'disks', 'disk_percent', 'memory_used_mb', 'cpu_percent', 'load_1', 'load_5', 'load_15', 'processes',
        'net_rx_rate', 'net_tx_rate', 'net_rx_bytes', 'net_tx_bytes', 'telemetry_ts', 'other_processes',
        'last_seen_at', 'connected_at', 'disconnected_at', 'reboot_required', 'restarts',
    ];

    /** The parts of alert_state about the services and their backups: they stay with the row. */
    private const array ROLE_ALERTS = ['services', ...BackupWatcher::STATE];

    /**
     * Swaps the two rows' hardware, in the caller's transaction, with both
     * rows locked. Jobs already sent to either daemon go with it, so its
     * reports find them; jobs held in the panel stay, and go to whichever
     * daemon the row has when they're sent. Both rows send their settings
     * to their daemon again and are scanned again.
     */
    public static function swap(Machine $a, Machine $b): void
    {
        DB::transaction(function () use ($a, $b) {
            $rows = Machine::query()->whereKey([$a->id, $b->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $first = $rows->get($a->id);
            $second = $rows->get($b->id);
            if ($first === null || $second === null) {
                return;
            }
            $raw = fn (Machine $m) => Arr::only($m->getAttributes(), self::HARDWARE);
            [$hardwareA, $hardwareB] = [$raw($first), $raw($second)];
            [$alertsA, $alertsB] = [$first->alert_state ?? [], $second->alert_state ?? []];
            $alerts = fn (array $own, array $other) => ($merged = [
                ...Arr::except($other, self::ROLE_ALERTS),
                ...Arr::only($own, self::ROLE_ALERTS),
            ]) === [] ? null : json_encode($merged);

            // uid and certificate_serial are unique: one row lets go of them first.
            Machine::query()->whereKey($second->id)->update(['uid' => null, 'certificate_serial' => null]);
            Machine::query()->whereKey($first->id)->update([
                ...$hardwareB,
                'alert_state' => $alerts($alertsA, $alertsB),
                'policy_pending' => true,
                'rescan_wanted_at' => now(),
                'updated_at' => now(),
            ]);
            Machine::query()->whereKey($second->id)->update([
                ...$hardwareA,
                'alert_state' => $alerts($alertsB, $alertsA),
                'policy_pending' => true,
                'rescan_wanted_at' => now(),
                'updated_at' => now(),
            ]);

            // A job a daemon has is reported with its uid, which now finds the other row.
            $sent = fn (Machine $m) => DaemonJob::query()->where('machine_id', $m->id)->whereIn('state', ['queued', 'running'])->where('held', false)->pluck('id')->all();
            [$jobsA, $jobsB] = [$sent($first), $sent($second)];
            DaemonJob::query()->whereKey($jobsA)->update(['machine_id' => $second->id]);
            DaemonJob::query()->whereKey($jobsB)->update(['machine_id' => $first->id]);

            // The server at a cloud provider, and the join token the daemon came in with, are the hardware's.
            $serverA = IntegrationServer::query()->where('machine_id', $first->id)->value('id');
            $serverB = IntegrationServer::query()->where('machine_id', $second->id)->value('id');
            IntegrationServer::query()->whereKey(array_filter([$serverA, $serverB]))->update(['machine_id' => null]);
            if ($serverA !== null) {
                IntegrationServer::query()->whereKey($serverA)->update(['machine_id' => $second->id]);
            }
            if ($serverB !== null) {
                IntegrationServer::query()->whereKey($serverB)->update(['machine_id' => $first->id]);
            }
            $enrolmentsA = DaemonEnrolment::query()->where('machine_id', $first->id)->pluck('id')->all();
            $enrolmentsB = DaemonEnrolment::query()->where('machine_id', $second->id)->pluck('id')->all();
            DaemonEnrolment::query()->whereKey($enrolmentsA)->update(['machine_id' => $second->id]);
            DaemonEnrolment::query()->whereKey($enrolmentsB)->update(['machine_id' => $first->id]);

            $a->refresh();
            $b->refresh();
            // A package's own links to the hardware (a cloud server it runs) follow it here.
            event(new MachinesSwapped($a, $b));
        });
    }
}
