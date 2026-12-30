<?php

namespace App\Support;

use App\Models\User;
use App\Models\Workspace;
use App\Support\Extensions\Extensions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Edition
{
    public static function selfHosted(): bool
    {
        return config('serveros.edition') === 'self-hosted';
    }

    // Every sign-up owns a workspace, so owning one isn't enough: it's the person who
    // installed the panel (its first account) or someone made an admin with admin:grant.
    public static function installAdmin(?User $user, Workspace $workspace): bool
    {
        return self::selfHosted() && $user !== null
            && $workspace->owner_id === $user->id && $user->can('manageSettings', $workspace)
            && ($user->is_admin || $user->id === self::installer());
    }

    /**
     * The account that installed the panel: the first one made on it. It's
     * written down rather than looked up, so when that account is deleted it
     * doesn't pass to whoever signed up next.
     */
    public static function installer(): ?int
    {
        $id = DB::table('install_identity')->where('id', 1)->value('installer_id');

        return is_numeric($id) ? (int) $id : null;
    }

    /** Called for every account made. */
    public static function signedUp(User $user): void
    {
        DB::table('install_identity')->insertOrIgnore(['id' => 1, 'install_id' => (string) Str::uuid(), 'created_at' => now()]);
        $install = DB::table('install_identity')->where('id', 1);
        if (User::query()->whereKeyNot($user->id)->doesntExist()) {
            // The first here, or the first since every account was deleted.
            $install->update(['installer_id' => $user->id]);
        } else {
            // Two people signing up to a new install at the same moment: the first of them.
            $install->whereNull('installer_id')->update(['installer_id' => User::query()->min('id')]);
        }
    }

    public static function withoutBilling(): bool
    {
        return self::selfHosted() && app(Extensions::class)->upgradeLink() === null;
    }

    public static function home(Request $request): RedirectResponse
    {
        return match (true) {
            $request->user() !== null => redirect()->route('dashboard'),
            User::query()->doesntExist() => redirect()->route('register'),
            default => redirect()->route('login'),
        };
    }
}
