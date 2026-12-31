<?php

namespace App\Support\Widgets;

use App\Models\User;
use App\Models\WidgetDevice;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The keys the ServerOS app's widgets read with. iOS draws widgets without
 * opening the app, so they can't use its session. A key reads the widgets'
 * numbers and nothing else, and goes with the sign-in it came from, like the
 * phone's alerts (PushDevices): signing that out empties the widgets, and a
 * sign-in that only ran out doesn't.
 */
final class WidgetDevices
{
    /** Where the session keeps its phone: [device id, whose it was]. */
    public const string SESSION = 'widget_device';

    public const string PREFIX = 'sow_';

    /** A key nobody used for this long is a phone that's gone. */
    public const int IDLE_DAYS = 90;

    /**
     * A key for this person's phone, or null when the one it has still works.
     *
     * @param  string|null  $current  the key the phone already has
     */
    public static function add(Request $request, User $user, ?string $current, ?string $name): ?string
    {
        WidgetDevice::query()->where('user_id', $user->id)->where('updated_at', '<', now()->subDays(self::IDLE_DAYS))->delete();

        $device = self::find($current);
        if ($device !== null && $device->user_id === $user->id) {
            $request->session()->put(self::SESSION, [$device->id, $user->id]);

            return null;
        }
        // Someone else signed in on this phone: their widgets are yours now.
        $device?->delete();
        self::forget($request->session());

        $secret = self::PREFIX.Str::random(48);
        $device = WidgetDevice::query()->create(['user_id' => $user->id, 'token_hash' => self::hash($secret), 'name' => $name]);
        $request->session()->put(self::SESSION, [$device->id, $user->id]);

        return $secret;
    }

    public static function find(?string $secret): ?WidgetDevice
    {
        if ($secret === null || ! str_starts_with($secret, self::PREFIX)) {
            return null;
        }

        return WidgetDevice::query()->where('token_hash', self::hash($secret))
            ->where('updated_at', '>=', now()->subDays(self::IDLE_DAYS))
            ->with('user')->first();
    }

    public static function used(WidgetDevice $device): void
    {
        if ($device->last_used_at === null || $device->last_used_at->lt(now()->subHour())) {
            $device->forceFill(['last_used_at' => now()])->saveQuietly();
        }
    }

    /** Empties the widgets on the phone this session is on. */
    public static function forget(Session $session): void
    {
        self::of($session->pull(self::SESSION))?->delete();
    }

    /** Empties them on every phone of someone's, but the one this request is from when it's given. */
    public static function forgetAll(User $user, ?Request $except = null): void
    {
        $keep = $except !== null && $except->hasSession() ? self::of($except->session()->get(self::SESSION))?->value('id') : null;

        WidgetDevice::query()->where('user_id', $user->id)
            ->when($keep !== null, fn (Builder $query) => $query->whereKeyNot($keep))
            ->delete();
    }

    /**
     * Empties them on the phone another session was on.
     *
     * @param  string  $payload  the session's, as the sessions table keeps it
     */
    public static function forgetSession(string $payload): void
    {
        $data = json_decode((string) base64_decode($payload, true), true);

        self::of(is_array($data) ? ($data[self::SESSION] ?? null) : null)?->delete();
    }

    private static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /** @return Builder<WidgetDevice>|null */
    private static function of(mixed $kept): ?Builder
    {
        [$id, $user] = is_array($kept) ? array_pad(array_values($kept), 2, null) : [null, null];

        return is_int($id) && is_int($user) ? WidgetDevice::query()->whereKey($id)->where('user_id', $user) : null;
    }
}
