<?php

namespace App\Support\Mobile;

use App\Models\User;

/**
 * The new dashboard's phone layout: a tab bar, a phone header with a back link, pull to refresh
 * and an offline bar, below 768px. It's built for the new dashboard only, so people on the
 * classic one keep the layout they have.
 */
final class MobileLayout
{
    /** Whether this person gets it (SERVEROS_MOBILE): on, off, or "staff" for the panel's admins only. */
    public static function enabled(?User $user): bool
    {
        if ($user === null || $user->dashboard_design !== User::NEW_ACCOUNT_DASHBOARD) {
            return false;
        }

        $setting = config('serveros.mobile');
        if ($setting === 'staff') {
            return $user->is_admin === true;
        }

        return filter_var($setting, FILTER_VALIDATE_BOOL);
    }
}
