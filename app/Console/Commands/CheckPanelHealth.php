<?php

namespace App\Console\Commands;

use App\Support\Edition;
use App\Support\Health\PanelHealth;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class CheckPanelHealth extends Command
{
    protected $signature = 'panel:check-health';

    protected $description = 'Check the panel’s HTTPS, tunnel, disk and background processes';

    public function handle(): int
    {
        if (! Edition::selfHosted()) {
            return self::SUCCESS;
        }

        $failed = false;
        $cert = PanelHealth::certificate(fresh: true);
        $tunnel = PanelHealth::tunnel(fresh: true);

        $this->line(match ($cert['status']) {
            'ok', 'expiring', 'expired' => "The certificate for {$cert['host']} expires {$cert['expiresAt']} ({$cert['daysLeft']} days).",
            'local' => "{$cert['host']} uses Caddy’s local certificate, which renews itself.",
            'cloudflare' => 'Cloudflare serves HTTPS for the panel.',
            'plain' => 'The panel isn’t on HTTPS.',
            'unreachable' => "Couldn’t read the certificate for {$cert['host']}.",
        });
        if ($tunnel !== null) {
            $this->line("Cloudflare Tunnel: {$tunnel['status']}.");
        }

        if (in_array($cert['status'], ['expiring', 'expired'], true)) {
            Log::warning('The panel’s HTTPS certificate expires soon.', ['host' => $cert['host'], 'expires_at' => $cert['expiresAt']]);
            PanelHealth::warnAdmins('panel.certificate_expiring', $cert['host'], ['expires_at' => $cert['expiresAt'], 'days' => $cert['daysLeft'], 'expired' => $cert['status'] === 'expired']);
            $this->warn('Fewer than '.PanelHealth::WARN_DAYS.' days left.');
            $failed = true;
        }

        $host = PanelHealth::host();
        if ($host['disk']['low']) {
            $this->warn("The panel’s disk is {$host['disk']['percent']}% full.");
            PanelHealth::warnAdmins('panel.disk_full', meta: ['percent' => $host['disk']['percent']]);
            $failed = true;
        }
        if ($host['scheduler'] !== null && ! $host['scheduler']['ok']) {
            $this->warn('No recent scheduler heartbeat.');
            PanelHealth::warnAdmins('panel.scheduler_stopped');
            $failed = true;
        }
        if ($host['worker'] !== null && ! $host['worker']['ok']) {
            $this->warn('No recent queue worker heartbeat.');
            PanelHealth::warnAdmins('panel.worker_stopped');
            $failed = true;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
