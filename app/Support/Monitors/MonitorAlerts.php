<?php

namespace App\Support\Monitors;

use App\Enums\WorkspaceRole;
use App\Models\Monitor;
use App\Models\MonitorIncident;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\MonitorAlert;
use App\Support\Integrations\Chat\ChatAlert;
use App\Support\Integrations\Chat\ChatTargets;
use App\Support\Integrations\Incidents\IncidentRouter;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

class MonitorAlerts
{
    public function __construct(private readonly HostResolver $resolver, private readonly ChatTargets $chats) {}

    public function down(Monitor $monitor, MonitorIncident $incident): void
    {
        $this->send($monitor, 'monitor.down', "{$monitor->name} is down", [
            $monitor->target(),
            $incident->cause,
        ], bad: true);
        app(IncidentRouter::class)->monitorDown($monitor, $incident);
    }

    public function recovered(Monitor $monitor, ?MonitorIncident $incident): void
    {
        $after = $incident !== null
            ? 'Back after '.self::duration((int) $incident->started_at->diffInSeconds($incident->resolved_at ?? now())).' down.'
            : 'Back up.';

        $this->send($monitor, 'monitor.up', "{$monitor->name} is back up", [
            $monitor->target(),
            $after,
        ], bad: false);
        app(IncidentRouter::class)->monitorUp($monitor, $incident);
    }

    public function certificateExpiring(Monitor $monitor): void
    {
        $days = max(0, (int) floor(now()->diffInDays($monitor->ssl_expires_at, false)));

        $this->send($monitor, 'certificate.expiring', "{$monitor->name}’s certificate expires in {$days} ".($days === 1 ? 'day' : 'days'), [
            $monitor->target(),
            'It expires on '.$monitor->ssl_expires_at?->toFormattedDayDateString().'. Renew it before then, or visitors get a security warning.',
        ], bad: true);
    }

    public function test(Workspace $workspace, string $url): ?string
    {
        return $this->post($url, [
            'event' => 'test',
            'text' => "Test from ServerOS: alerts for {$workspace->name} will arrive here.",
            'content' => "Test from ServerOS: alerts for {$workspace->name} will arrive here.",
        ]);
    }

    /**
     * @param  list<string>  $lines
     */
    private function send(Monitor $monitor, string $event, string $subject, array $lines, bool $bad): void
    {
        $workspace = $monitor->workspace;
        if (! $monitor->alerts || $monitor->muted()) {
            if ($monitor->alerts && ! $bad) {
                $this->resolvedQuietly($workspace, $event, $subject, $lines, $workspace->url('/monitors/'.$monitor->id), 'Open the monitor', [
                    'monitor' => ['id' => $monitor->id, 'name' => $monitor->name, 'target' => $monitor->target(), 'status' => $monitor->status],
                ]);
            }

            return;
        }

        $service = $bad ? rescue(fn () => MonitorService::of($monitor), null, false) : null;
        $this->notify($workspace, $event, $subject, $lines, $workspace->url('/monitors/'.$monitor->id), $bad, 'Open the monitor', [
            'monitor' => [
                'id' => $monitor->id,
                'name' => $monitor->name,
                'target' => $monitor->target(),
                'status' => $monitor->status,
            ],
            ...($service !== null && $service['managed'] ? [
                'machine' => ['id' => $service['machine'], 'name' => $service['machineName']],
                'service' => ['key' => $service['key'], 'name' => $service['name']],
            ] : []),
        ]);
    }

    /**
     * @param  list<string>  $lines
     * @param  array<string, mixed>  $extra  more fields for the webhook body
     */
    public function notify(Workspace $workspace, string $event, string $subject, array $lines, string $url, bool $bad, string $actionLabel, array $extra = []): void
    {
        if (! AlertKinds::allows($workspace, $event)) {
            return;
        }

        if ($workspace->alert_email ?? true) {
            $recipients = $this->recipients($workspace, $bad);
            if ($recipients->isNotEmpty()) {
                try {
                    Notification::send($recipients, new MonitorAlert($subject, $lines, $url, $bad, $actionLabel, $workspace->id));
                } catch (Throwable $e) {
                    Log::warning('Alert email failed', ['workspace' => $workspace->id, 'event' => $event, 'error' => $e->getMessage()]);
                }
            }
        }

        $this->webhook($workspace, $event, $subject.': '.implode(' ', $lines).' '.$url, $url, $extra,
            new ChatAlert($workspace, $event, $subject, $lines, $url, $bad, $actionLabel, $extra));
    }

    /**
     * A problem fixed while its alerts are quiet (a muted monitor, a machine
     * in maintenance): chats edit the alert still open, nothing new goes out.
     *
     * @param  list<string>  $lines
     * @param  array<string, mixed>  $extra
     */
    public function resolvedQuietly(Workspace $workspace, string $event, string $subject, array $lines, string $url, string $actionLabel, array $extra = []): void
    {
        $this->chats->deliver((new ChatAlert($workspace, $event, $subject, $lines, $url, false, $actionLabel, $extra))->quietly());
    }

    /**
     * A deploy that finished, for the chats that post every deploy (a
     * Discord deploys channel). Not an alert: muted kinds don't apply.
     *
     * @param  list<string>  $lines
     * @param  array<string, mixed>  $extra
     */
    public function deployNotice(Workspace $workspace, string $subject, array $lines, string $url, bool $failed, array $extra = []): void
    {
        $this->chats->deliver(new ChatAlert($workspace, ChatAlert::DEPLOY_NOTICE, $subject, $lines, $url, $failed, 'Open the deploy', $extra));
    }

    /**
     * Post to the workspace's webhook, if it has one (Slack reads `text`,
     * Discord `content`), and to its chats (ChatTargets: its Telegram chat,
     * a Discord server). Failures are logged, never thrown.
     *
     * @param  array<string, mixed>  $extra  more fields for the body
     */
    public function webhook(Workspace $workspace, string $event, string $text, string $url, array $extra = [], ?ChatAlert $alert = null): void
    {
        $this->chats->deliver($alert ?? ChatAlert::plain($workspace, $event, $text, $url, $extra));

        if (! is_string($workspace->alert_webhook_url) || $workspace->alert_webhook_url === '') {
            return;
        }

        $error = $this->post($workspace->alert_webhook_url, [
            'event' => $event,
            'text' => $text,
            'content' => $text,
            'url' => $url,
            ...$extra,
        ]);
        if ($error !== null) {
            Log::warning('Alert webhook failed', ['workspace' => $workspace->id, 'event' => $event, 'error' => $error]);
        }
    }

    /** @return Collection<int, User> */
    private function recipients(Workspace $workspace, bool $bad = true): Collection
    {
        return $workspace->members()
            ->withPivot(['role', 'alert_emails'])
            ->wherePivotIn('role', [WorkspaceRole::Owner->value, WorkspaceRole::Admin->value])
            ->get()
            ->filter(fn (User $user) => match ($user->pivot->alert_emails ?? 'all') {
                'none' => false,
                'problems' => $bad,
                default => true,
            })
            ->unique('id')
            ->values();
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function post(string $url, array $body): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (! str_starts_with(strtolower($url), 'https://') || ! is_string($host)) {
            return 'The webhook needs an https:// address.';
        }
        $addresses = $this->resolver->resolve($host);
        if ($addresses === []) {
            return 'That address can’t be reached from the panel.';
        }
        $ip = str_contains($addresses[0], ':') ? "[{$addresses[0]}]" : $addresses[0];
        $port = parse_url($url, PHP_URL_PORT) ?? 443;

        try {
            $response = Http::timeout(8)
                ->withOptions(['allow_redirects' => false, ...HostResolver::NO_PROXY, 'curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$ip}"]]])
                ->withHeaders(['User-Agent' => MonitorProbe::USER_AGENT])
                ->post($url, $body);
        } catch (Throwable $e) {
            return 'Couldn’t reach the webhook.';
        }

        return $response->successful() ? null : "The webhook answered {$response->status()}.";
    }

    public static function duration(int $seconds): string
    {
        return match (true) {
            $seconds < 60 => "{$seconds} s",
            $seconds < 3600 => intdiv($seconds, 60).' min',
            $seconds < 86400 => intdiv($seconds, 3600).' h '.intdiv($seconds % 3600, 60).' min',
            default => intdiv($seconds, 86400).' d '.intdiv($seconds % 86400, 3600).' h',
        };
    }
}
