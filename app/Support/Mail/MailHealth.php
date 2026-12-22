<?php

namespace App\Support\Mail;

use App\Mail\TestEmail;
use App\Models\MailFailure;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

// What the panel's email looks like from the inside: where it sends, when it last worked, and what failed.
class MailHealth
{
    public const KEEP = 50;

    public const SHOWN = 10;

    private const LAST_SENT = 'mail-health:last-sent';

    public static function sent(): void
    {
        Cache::forever(self::LAST_SENT, now()->getTimestamp());
    }

    public static function record(Throwable $e, ?string $mailer = null): void
    {
        try {
            MailFailure::query()->create([
                'mailer' => Str::limit($mailer ?? (string) config('mail.default'), 40, ''),
                'error' => Str::limit(self::redact($e->getMessage() ?: $e::class), 2000),
            ]);

            $cutoff = MailFailure::query()->orderByDesc('id')->skip(self::KEEP)->value('id');
            if ($cutoff !== null) {
                MailFailure::query()->where('id', '<=', $cutoff)->delete();
            }
        } catch (Throwable) {
            // Recording a failure must never become a second failure, for example when the database is down too.
        }
    }

    // Sends the test email to the person asking. Returns null when it went, or the error when it didn't.
    public static function sendTest(User $user): ?string
    {
        try {
            Mail::to($user->email)->send(new TestEmail);
        } catch (Throwable $e) {
            self::record($e);

            return self::redact($e->getMessage() ?: $e::class);
        }

        return null;
    }

    /**
     * @return array{mailer: string, transport: string, routes: list<array{mailer: string, transport: string, host: string|null}>, delivers: bool, from: string|null, lastSentAt: string|null, failures: list<array{id: int, mailer: string, error: string, at: string}>}
     */
    public static function props(): array
    {
        $default = (string) config('mail.default');
        $transport = self::transport($default);
        $routes = in_array($transport, ['failover', 'roundrobin'], true)
            ? array_map(fn (string $name) => self::route($name), array_values(array_map('strval', (array) config("mail.mailers.{$default}.mailers", []))))
            : [self::route($default)];
        $lastSent = Cache::get(self::LAST_SENT);

        return [
            'mailer' => $default,
            'transport' => $transport,
            'routes' => $routes,
            'delivers' => collect($routes)->contains(fn (array $route) => ! in_array($route['transport'], ['log', 'array', ''], true)),
            'from' => ((string) config('mail.from.address')) ?: null,
            // Redis (and some other stores) return the timestamp as a numeric string rather than an int.
            'lastSentAt' => is_numeric($lastSent) ? now()->setTimestamp((int) $lastSent)->toIso8601String() : null,
            'failures' => array_values(MailFailure::query()->latest('id')->limit(self::SHOWN)->get()
                ->map(fn (MailFailure $failure) => [
                    'id' => $failure->id,
                    'mailer' => $failure->mailer,
                    'error' => $failure->error,
                    'at' => $failure->created_at->toIso8601String(),
                ])->all()),
        ];
    }

    /** @return array{mailer: string, transport: string, host: string|null} */
    private static function route(string $mailer): array
    {
        $host = config("mail.mailers.{$mailer}.host");
        $port = config("mail.mailers.{$mailer}.port");

        return [
            'mailer' => $mailer,
            'transport' => self::transport($mailer),
            'host' => is_string($host) && $host !== '' ? $host.($port ? ':'.$port : '') : null,
        ];
    }

    private static function transport(string $mailer): string
    {
        return (string) config("mail.mailers.{$mailer}.transport", '');
    }

    // Transport errors don't normally carry secrets, but take out any configured one in case a provider echoes it.
    private static function redact(string $message): string
    {
        $candidates = [config('services.resend.key'), config('services.postmark.token'), config('services.ses.secret')];
        foreach ((array) config('mail.mailers', []) as $mailer) {
            if (is_array($mailer)) {
                $candidates[] = $mailer['password'] ?? null;
                $candidates[] = $mailer['url'] ?? null;
            }
        }
        $secrets = array_values(array_unique(array_filter($candidates, fn (mixed $secret) => is_string($secret) && strlen($secret) >= 4)));

        return $secrets === [] ? $message : str_replace($secrets, '[hidden]', $message);
    }
}
