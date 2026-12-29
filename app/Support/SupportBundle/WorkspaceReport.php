<?php

namespace App\Support\SupportBundle;

use App\Models\DaemonJob;
use App\Models\Machine;
use App\Models\Monitor;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Deploys\AppReleases;
use App\Support\Deploys\DeployFailure;
use App\Support\Edition;
use App\Support\Updates\PanelUpdates;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Number;
use Illuminate\Support\Str;

/**
 * What someone helping a workspace asks for first, as one text file its
 * people can read before they share it: their machines, what failed lately
 * and which monitors are down. Unlike SupportBundle it says nothing about
 * the install, so any member can have it. Secrets, IP addresses and email
 * addresses are taken out.
 */
final class WorkspaceReport
{
    private const int DAYS = 14;

    private const int JOBS = 10;

    private const int LOG_LINES = 30;

    private const int LINE_CHARS = 400;

    private const array FAILED = ['failed', 'timed_out', 'refused'];

    // Where a job's command keeps values people typed in, such as an app's variables.
    private const array SECRET_MAPS = ['env', 'secrets', 'args'];

    public function __construct(private readonly Workspace $workspace) {}

    public static function filename(): string
    {
        return 'serveros-report-'.now()->format('Y-m-d-Hi').'.txt';
    }

    public function text(User $user, ?string $browser = null): string
    {
        $machines = $this->workspace->machines()->orderBy('name')->get();
        $jobs = $this->failedJobs();

        $head = [
            'ServerOS support report',
            'Made:       '.self::time(now()),
            'Workspace:  '.$this->workspace->name.' ('.$this->workspace->slug.')',
            'Your role:  '.($this->workspace->roleOf($user)->value ?? 'none'),
            'Dashboard:  '.PanelUpdates::current().(Edition::selfHosted() ? ', self-hosted' : ', hosted by ServerOS'),
        ];
        $rest = [
            '',
            'Passwords, keys, IP addresses and email addresses are taken out.',
            ...self::heading('Machines', $machines->count()),
            ...($machines->isEmpty() ? ['None connected.'] : $machines->flatMap(fn (Machine $machine) => $this->machine($machine))->all()),
            ...self::heading('Failed in the last '.self::DAYS.' days', $jobs->count()),
            ...($jobs->isEmpty() ? ['Nothing.'] : $jobs->take(self::JOBS)->flatMap(fn (DaemonJob $job) => $this->job($job))->all()),
            ...($jobs->count() > self::JOBS ? ['', 'Only the newest '.self::JOBS.' are written out.'] : []),
            ...$this->monitors(),
        ];

        $clean = fn (array $lines): string => self::withoutAddresses((new Redactor)->text(implode("\n", $lines)));

        // A browser's version (143.0.0.0) reads like an IP address, so its line isn't searched for them.
        return implode("\n", [
            $clean($head),
            'Browser:    '.(new Redactor)->text(Str::limit($browser ?: 'unknown', 250)),
            $clean($rest),
        ])."\n";
    }

    /** @return Collection<int, DaemonJob> */
    private function failedJobs(): Collection
    {
        return DaemonJob::query()
            ->with('machine')
            ->whereIn('machine_id', $this->workspace->machines()->select('id'))
            ->whereIn('state', self::FAILED)
            // What people type in a console stays out, whoever makes the report.
            ->whereNotIn('kind', DaemonJob::CONSOLE_KINDS)
            ->where('created_at', '>=', now()->subDays(self::DAYS))
            ->latest()
            ->limit(100)
            ->get();
    }

    /** @return list<string> */
    private function machine(Machine $machine): array
    {
        $facts = $machine->facts ?? [];
        $fact = fn (string $key): ?string => is_scalar($facts[$key] ?? null) && $facts[$key] !== '' ? (string) $facts[$key] : null;

        $services = collect(AppReleases::visible($machine))->filter(fn (array $service) => empty($service['hidden']));
        $stopped = $services
            ->filter(fn (array $service) => is_string($service['status'] ?? null) && ! in_array($service['status'], ['running', 'unknown'], true))
            ->map(fn (array $service) => ($service['label'] ?? $service['name'] ?? $service['key'] ?? '?').' ('.$service['status'].')')
            ->values();

        $use = array_filter([
            $machine->cpu_percent !== null ? "CPU {$machine->cpu_percent}%" : null,
            $machine->memory_used_mb !== null ? 'memory '.Number::fileSize($machine->memory_used_mb * 1024 * 1024)
                .(is_numeric($facts['memory_bytes'] ?? null) ? ' of '.Number::fileSize((int) $facts['memory_bytes']) : '') : null,
            $machine->fullestDisk() !== null ? "fullest disk {$machine->fullestDisk()}%" : null,
            $machine->load_1 !== null ? 'load '.round($machine->load_1, 2) : null,
        ]);

        return [
            '',
            $machine->name.': '.match (true) {
                $machine->uid === null => 'not connected yet',
                $machine->isOnline() => 'online',
                default => 'offline, last heard from '.($machine->last_seen_at ? self::time($machine->last_seen_at) : 'never'),
            },
            '  System:    '.(implode(', ', array_filter([
                trim($fact('os').' '.$fact('os_version')),
                $fact('arch'),
                $fact('kernel') ? 'kernel '.$fact('kernel') : null,
                $fact('docker_version') ? 'Docker '.$fact('docker_version') : null,
            ])) ?: 'not known yet'),
            '  Daemon:    '.($machine->daemon_version ?: 'not known yet'),
            ...($use !== [] ? ['  Using:     '.implode(', ', $use)] : []),
            '  Updates:   '.($machine->updates_checked_at === null ? 'not checked yet'
                : "{$machine->updates_count} waiting, {$machine->security_updates_count} for security".($machine->needsReboot() ? ', restart needed' : '')),
            '  Services:  '.$services->count().($stopped->isNotEmpty() ? ', not running: '.$stopped->take(20)->implode(', ') : ''),
        ];
    }

    /** @return list<string> */
    private function job(DaemonJob $job): array
    {
        $error = is_array($job->error) ? $job->error : [];
        $message = is_string($error['message'] ?? null) ? $error['message'] : '';
        $phase = is_string($error['phase'] ?? null) ? $error['phase'] : $job->phase;
        $log = array_values(array_filter($job->log ?? [], 'is_string'));
        $log = $log !== [] ? $log : array_values(array_filter(is_array($error['output_tail'] ?? null) ? $error['output_tail'] : [], 'is_string'));
        $cause = DeployFailure::explain($job)['cause'] ?? null;

        // The values the app was given, so one printed in the log goes too.
        $redactor = new Redactor(self::given($job->command['job'] ?? []));

        // Redacted as one text and before it is cut, so a private key over many lines goes whole.
        $tail = array_slice(explode("\n", $redactor->text(implode("\n", $log))), -self::LOG_LINES);

        return [
            '',
            self::time($job->created_at).'  '.str_replace('_', ' ', $job->kind).($job->service ? " of {$job->service}" : '')." on {$job->machine->name}",
            '  '.str_replace('_', ' ', $job->state).($phase ? " at {$phase}" : '').($message !== '' ? ': '.self::line($redactor->text($message)) : ''),
            ...($cause !== null ? ['  Likely why: '.self::line($redactor->text($cause))] : []),
            ...($log !== [] ? ['  Last lines:', ...array_map(fn (string $line) => '    '.self::line($line), $tail)] : []),
        ];
    }

    /** @return list<string> */
    private function monitors(): array
    {
        $down = $this->workspace->monitors()
            ->where('paused', false)
            ->whereHas('incidents', fn (Builder $query) => $query->whereNull('resolved_at'))
            ->with('openIncident')
            ->orderBy('name')
            ->get();

        return [
            ...self::heading('Monitors down', $down->count()),
            ...($down->isEmpty() ? ['None.'] : $down->take(30)->map(fn (Monitor $monitor) => $monitor->name
                .($monitor->openIncident ? ', since '.self::time($monitor->openIncident->started_at).': '.self::line($monitor->openIncident->cause) : ''))->all()),
        ];
    }

    /** @return list<string> */
    private static function heading(string $title, int $count): array
    {
        $line = "{$title} ({$count})";

        return ['', '', $line, str_repeat('-', mb_strlen($line))];
    }

    private static function time(?CarbonInterface $at): string
    {
        return $at === null ? 'unknown' : $at->copy()->utc()->format('Y-m-d H:i').' UTC';
    }

    private static function line(string $text): string
    {
        return Str::limit(trim((string) preg_replace('/\s+/', ' ', $text)), self::LINE_CHARS, '…');
    }

    /** @return list<string> */
    private static function given(mixed $spec, bool $typed = false): array
    {
        $values = [];
        foreach (is_array($spec) ? $spec : [] as $key => $value) {
            $typedHere = $typed || in_array($key, self::SECRET_MAPS, true);
            if (is_array($value)) {
                array_push($values, ...self::given($value, $typedHere));
            } elseif ($typedHere && is_string($value)) {
                $values[] = $value;
            }
        }

        return $values;
    }

    /** IP addresses, but for this machine's own (127.0.0.1), and email addresses. */
    private static function withoutAddresses(string $text): string
    {
        $mask = fn (int $flag) => fn (array $match): string => filter_var($match[0], FILTER_VALIDATE_IP, $flag) !== false
            && ! in_array($match[0], ['127.0.0.1', '0.0.0.0', '::', '::1'], true) ? '[ip]' : $match[0];

        $text = (string) preg_replace_callback('/(?<![\w.])\d{1,3}(?:\.\d{1,3}){3}(?![\w]|\.\d)/', $mask(FILTER_FLAG_IPV4), $text);
        $text = (string) preg_replace_callback('/(?<![\w:])[0-9a-f]{0,4}(?::[0-9a-f]{0,4}){2,7}(?![\w:])/i', $mask(FILTER_FLAG_IPV6), $text);

        return (string) preg_replace('/(?<![\w.+\-])(?!git@)[\w.+\-]+@[\w\-]+(?:\.[\w\-]+)*\.[a-z]{2,}\b/i', '[email]', $text);
    }
}
