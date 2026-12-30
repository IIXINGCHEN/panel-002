<?php

namespace App\Support\Push;

use App\Models\PushDevice;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Which phones get someone's alerts. Each is tied to the sign-in it was
 * turned on from: signing that out, from the phone or from another device,
 * stops its alerts too. A sign-in that only ran out keeps them.
 */
final class PushDevices
{
    /** Where the session keeps its phone: [device id, whose it was]. The phone may be someone else's by now. */
    public const string SESSION = 'push_device';

    /**
     * @param  array{token: string, app: string, sandbox: bool, name: string|null}  $phone
     * @return array{device: PushDevice, new: bool} new when alerts weren't on for this person on this phone
     */
    public static function add(Request $request, User $user, array $phone): array
    {
        $token = strtolower($phone['token']);
        $hash = hash('sha256', $token);
        $before = PushDevice::query()->where('token_hash', $hash)->value('user_id');
        $device = PushDevice::query()->updateOrCreate(['token_hash' => $hash], [
            'user_id' => $user->id,
            'token' => $token,
            'app' => $phone['app'],
            'sandbox' => $phone['sandbox'],
            'name' => $phone['name'],
            'locale' => app()->getLocale(),
        ]);

        // Apple gives a phone a new token now and then: the old one goes.
        self::of($request->session()->get(self::SESSION))?->whereKeyNot($device->id)->delete();
        $request->session()->put(self::SESSION, [$device->id, $user->id]);

        return ['device' => $device, 'new' => $before !== $user->id];
    }

    /** The phone this sign-in is on, if its alerts are on. */
    public static function current(Request $request): ?PushDevice
    {
        if (! $request->hasSession() || $request->user() === null) {
            return null;
        }

        return self::of($request->session()->get(self::SESSION))?->where('user_id', $request->user()->id)->first();
    }

    /** Stops alerts on the phone this session is on. */
    public static function forget(Session $session): bool
    {
        return (int) self::of($session->pull(self::SESSION))?->delete() > 0;
    }

    /** Stops them on every phone of someone's, but the one this request is from when it's given. */
    public static function forgetAll(User $user, ?Request $except = null): void
    {
        $keep = $except === null ? null : self::current($except);

        PushDevice::query()->where('user_id', $user->id)
            ->when($keep !== null, fn (Builder $query) => $query->whereKeyNot($keep?->id))
            ->delete();
    }

    /**
     * Stops them on the phone another session was on.
     *
     * @param  string  $payload  the session's, as the sessions table keeps it
     */
    public static function forgetSession(string $payload): void
    {
        $data = json_decode((string) base64_decode($payload, true), true);

        self::of(is_array($data) ? ($data[self::SESSION] ?? null) : null)?->delete();
    }

    /** @return Builder<PushDevice>|null */
    private static function of(mixed $kept): ?Builder
    {
        [$id, $user] = is_array($kept) ? array_pad(array_values($kept), 2, null) : [null, null];

        return is_int($id) && is_int($user) ? PushDevice::query()->whereKey($id)->where('user_id', $user) : null;
    }
}
