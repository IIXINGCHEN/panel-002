<?php

namespace App\Support\Push;

use App\Enums\WorkspaceRole;
use App\Jobs\SendPush;
use App\Models\PushDevice;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Integrations\Chat\ChatAlert;
use App\Support\Integrations\Chat\ChatTarget;
use Illuminate\Support\Collection;

/**
 * A workspace's alerts, on the phones of the people who get them: the owners
 * and admins its alert emails go to, each with a say of their own
 * (alert_phone), wherever they turned alerts on in the ServerOS app.
 */
final class PhoneAlerts implements ChatTarget
{
    public function deliver(ChatAlert $alert): void
    {
        // Every finished deploy is for chats that ask for them, and a quiet edit has no message to edit here.
        if (! Apns::ready() || $alert->isDeployNotice() || $alert->editOnly) {
            return;
        }

        $people = self::people($alert->workspace, $alert->bad);
        if ($people->isEmpty()) {
            return;
        }

        PushDevice::query()->whereIn('user_id', $people->modelKeys())->get()
            ->each(fn (PushDevice $device) => SendPush::dispatch($device->id, PushMessage::fromAlert($alert, $device->locale)));
    }

    /** @return Collection<int, User>&\Illuminate\Database\Eloquent\Collection<int, User> */
    private static function people(Workspace $workspace, bool $bad): Collection
    {
        return $workspace->members()
            ->withPivot(['role', 'alert_phone'])
            ->wherePivotIn('role', [WorkspaceRole::Owner->value, WorkspaceRole::Admin->value])
            ->get()
            ->filter(fn (User $user) => match ($user->pivot->alert_phone ?? 'all') {
                'none' => false,
                'problems' => $bad,
                default => true,
            })
            ->values();
    }
}
