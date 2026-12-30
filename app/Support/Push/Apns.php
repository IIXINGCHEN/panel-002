<?php

namespace App\Support\Push;

use App\Models\PushDevice;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Apple's push service: sends one alert to one phone, signed with the key
 * in config/push.php. Off until that's set.
 */
final class Apns
{
    /** Answers that mean this phone won't get alerts at this token again. */
    private const array GONE = ['BadDeviceToken', 'DeviceTokenNotForTopic', 'ExpiredToken', 'Unregistered'];

    /** Apple turns down a signed token over an hour old, and ones made more often than every 20 minutes. */
    private const int TOKEN_MINUTES = 45;

    public static function ready(): bool
    {
        return filled(config('push.apns.private_key')) && filled(config('push.apns.key_id')) && filled(config('push.apns.team_id'));
    }

    /** @return list<string> */
    public static function apps(): array
    {
        $apps = config('push.apns.apps');

        return is_array($apps) ? array_values(array_filter($apps, 'is_string')) : [];
    }

    /**
     * @return bool whether the phone is still there to send to
     *
     * @throws ApnsBusy when Apple asks to try again later, or can't be reached
     * @throws RuntimeException when the key or the alert is wrong, which trying again won't fix
     */
    public function send(PushDevice $device, PushMessage $message): bool
    {
        $response = $this->post($device, $message, self::token());
        if (in_array($response->json('reason'), ['ExpiredProviderToken'], true)) {
            Cache::forget(self::cacheKey());
            $response = $this->post($device, $message, self::token());
        }
        if ($response->successful()) {
            return true;
        }

        $reason = is_string($response->json('reason')) ? $response->json('reason') : 'no reason given';
        if ($response->status() === 410 || in_array($reason, self::GONE, true)) {
            return false;
        }
        if ($response->status() === 429 || $response->serverError()) {
            throw new ApnsBusy("Apple answered {$response->status()}: {$reason}.");
        }

        throw new RuntimeException("Apple turned down a phone alert ({$response->status()}: {$reason}).");
    }

    private function post(PushDevice $device, PushMessage $message, string $token): Response
    {
        $host = $device->sandbox ? 'api.sandbox.push.apple.com' : 'api.push.apple.com';

        try {
            return Http::withOptions(['version' => 2.0, 'allow_redirects' => false])
                ->withToken($token, 'bearer')
                ->withHeaders([
                    'apns-topic' => $device->app,
                    'apns-push-type' => 'alert',
                    'apns-priority' => $message->quiet ? '5' : '10',
                    // Yesterday's outage is no use to a phone that was off since.
                    'apns-expiration' => (string) now()->addDay()->getTimestamp(),
                    // The alert that says it's fixed replaces the one that said it broke.
                    'apns-collapse-id' => substr(hash('sha256', $message->thread), 0, 40),
                ])
                ->connectTimeout(5)
                ->timeout(15)
                ->post("https://{$host}/3/device/{$device->token}", $message->payload());
        } catch (ConnectionException) {
            // Its message has the address, and so the phone's token, in it.
            throw new ApnsBusy('Couldn’t reach Apple’s push service.');
        }
    }

    private static function token(): string
    {
        return Cache::remember(self::cacheKey(), now()->addMinutes(self::TOKEN_MINUTES), function (): string {
            try {
                return JWT::encode(
                    ['iss' => (string) config('push.apns.team_id'), 'iat' => now()->getTimestamp()],
                    self::key(),
                    'ES256',
                    (string) config('push.apns.key_id'),
                );
            } catch (Throwable) {
                throw new RuntimeException('APNS_PRIVATE_KEY isn’t a valid key. It’s the contents of the .p8 file from Apple.');
            }
        });
    }

    /** Another key in .env starts with its own token. */
    private static function cacheKey(): string
    {
        return 'apns:token:'.substr(hash('sha256', config('push.apns.key_id').'|'.config('push.apns.team_id').'|'.config('push.apns.private_key')), 0, 16);
    }

    private static function key(): string
    {
        $key = trim((string) config('push.apns.private_key'));
        if (! str_contains($key, 'BEGIN')) {
            $key = (string) base64_decode($key, true);
        }

        return str_replace('\n', "\n", $key);
    }
}
