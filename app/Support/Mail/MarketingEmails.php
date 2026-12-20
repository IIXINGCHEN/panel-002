<?php

namespace App\Support\Mail;

use App\Models\AccountEvent;
use App\Models\User;
use App\Support\Edition;

/**
 * Whether someone said yes to ServerOS's own emails about updates, new
 * features, community events and offers. Off until they tick it at sign-up
 * or turn it on in their profile; `marketing_emails_at` is when they did.
 */
class MarketingEmails
{
    /** Only ServerOS's hosted panel asks: a self-hosted panel isn't run by ServerOS. */
    public static function offered(): bool
    {
        return ! Edition::selfHosted();
    }

    /**
     * Records the change in the account's history. False when it was already so.
     *
     * @param  'signup'|'settings'|'unsubscribe'  $from
     */
    public static function set(User $user, bool $on, string $from): bool
    {
        if ($on === ($user->marketing_emails_at !== null)) {
            return false;
        }

        $user->forceFill(['marketing_emails_at' => $on ? now() : null])->save();
        AccountEvent::record($user, $on ? 'marketing_emails.on' : 'marketing_emails.off', ['from' => $from]);

        return true;
    }
}
