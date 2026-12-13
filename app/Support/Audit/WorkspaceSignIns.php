<?php

namespace App\Support\Audit;

use App\Models\AccountEvent;
use App\Models\Activity;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\Request;

/**
 * A sign-in belongs to the account, not to a workspace, so it goes in the record of each workspace
 * the person opens after it: once per sign-in, with how they signed in. Workspaces they belong to
 * but don't open never hear of it, so one team doesn't see when someone works for another.
 */
final class WorkspaceSignIns
{
    public const string SESSION = 'audit.signed_in_to';

    public static function opened(Request $request, Workspace $workspace, User $user): void
    {
        if (! $request->hasSession()) {
            return;
        }
        $seen = array_map('intval', (array) $request->session()->get(self::SESSION, []));
        if (in_array($workspace->id, $seen, true)) {
            return;
        }
        $request->session()->put(self::SESSION, [...$seen, $workspace->id]);

        $signIn = AccountEvent::query()->where('user_id', $user->id)
            ->whereIn('event', ['signin', 'account.created'])
            ->latest('id')->first();
        if ($signIn === null) {
            return;
        }
        // A session picked up again ("remember me") is the same sign-in, already in the record.
        $already = Activity::query()->where('workspace_id', $workspace->id)->where('user_id', $user->id)
            ->where('action', 'sign_in')->where('meta->event', (string) $signIn->id)->exists();
        if ($already) {
            return;
        }

        Activity::record($workspace, 'sign_in', null, null, $user, array_filter([
            'event' => (string) $signIn->id,
            'method' => $signIn->method,
            'two_factor' => ($signIn->meta['two_factor'] ?? false) === true ?: null,
            'country' => $signIn->country,
            'at' => $signIn->created_at->toIso8601String(),
        ], fn ($v) => $v !== null && $v !== ''));
    }

    /** A new sign-in: every workspace hears of it again. */
    public static function forget(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->forget(self::SESSION);
        }
    }
}
