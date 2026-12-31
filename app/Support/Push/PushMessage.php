<?php

namespace App\Support\Push;

use App\Models\Workspace;
use App\Support\Integrations\Chat\ChatAlert;
use Illuminate\Support\Str;

/**
 * One alert as a phone shows it. A locked phone shows only the title, so the title names the kind
 * of event and never a machine, a person or an address; the body says which and why once the phone
 * is unlocked. The path is the page it opens, relative to the panel the app is signed in to, and
 * the thread groups alerts about the same thing together. A quiet one makes no sound.
 */
final readonly class PushMessage
{
    /** What a locked phone says, by event. */
    private const array TITLES = [
        'machine.offline' => 'Machine offline',
        'machine.online' => 'Machine back online',
        'machine.disk' => 'Disk almost full',
        'machine.memory' => 'Memory almost full',
        'machine.memory_ok' => 'Memory back to normal',
        'machine.cpu' => 'CPU very busy',
        'machine.cpu_ok' => 'CPU back to normal',
        'service.down' => 'Service stopped',
        'service.up' => 'Service running again',
        'service.crash_loop' => 'Service keeps restarting',
        'deploy.failed' => 'Deploy failed',
        'deploy.recovered' => 'Deploy working again',
        'backup.failed' => 'Backup failed',
        'backup.recovered' => 'Backup working again',
        'backup.late' => 'Backup late',
        'backup.caught_up' => 'Backup working again',
        'backup.off' => 'Backups are off',
        'monitor.down' => 'Monitor down',
        'monitor.up' => 'Monitor back up',
        'chart.over' => 'Chart past its limit',
        'chart.ok' => 'Chart back within its limit',
        'certificate.expiring' => 'Certificate expiring',
        'workflow.failed' => 'Workflow failed',
        'daemon.update_waiting' => 'Update waiting',
        'security.vulnerability' => 'Security update needed',
    ];

    private const int MAX_BODY = 240;

    public function __construct(
        public string $title,
        public string $body,
        public string $path,
        public string $thread,
        public bool $quiet = false,
    ) {}

    public static function fromAlert(ChatAlert $alert, ?string $locale = null): self
    {
        // An alert that arrives as one line ends with its address, which the tap opens anyway.
        $subject = trim(str_replace($alert->url, '', $alert->subject));
        $body = implode(' ', [Str::finish($subject, '.'), ...$alert->lines]);

        return new self(
            title: (string) __(self::TITLES[$alert->event] ?? ($alert->bad ? 'Something needs a look' : 'Good news'), [], $locale),
            body: Str::limit((string) preg_replace('/\s+/', ' ', $body), self::MAX_BODY, '…'),
            path: self::path($alert->workspace, $alert->url),
            thread: "workspace:{$alert->workspace->id}:".($alert->thread() ?? $alert->event),
            quiet: ! $alert->bad,
        );
    }

    /** A page's path on the workspace's dashboard, without the host. An address anywhere else opens the workspace. */
    public static function path(Workspace $workspace, string $url): string
    {
        $home = $workspace->url();
        if (str_starts_with($url, '/')) {
            $url = $workspace->url($url);
        }
        if (parse_url($url, PHP_URL_HOST) !== parse_url($home, PHP_URL_HOST)) {
            $url = $home;
        }
        $query = parse_url($url, PHP_URL_QUERY);

        return (parse_url($url, PHP_URL_PATH) ?: '/').(is_string($query) && $query !== '' ? '?'.$query : '');
    }

    /** @return array{title: string, body: string, path: string, thread: string} */
    public function toArray(): array
    {
        return [
            'title' => $this->title,
            'body' => $this->body,
            'path' => $this->path,
            'thread' => $this->thread,
        ];
    }

    /** @return array<string, mixed> as Apple's push service takes it */
    public function payload(): array
    {
        return [
            'aps' => [
                'alert' => ['title' => $this->title, 'body' => $this->body],
                // Lets an iPhone with previews hidden show the title alone (Notifications.swift).
                'category' => 'alert',
                'thread-id' => $this->thread,
                ...($this->quiet ? ['interruption-level' => 'passive'] : ['sound' => 'default', 'badge' => 1]),
            ],
            'path' => $this->path,
        ];
    }
}
