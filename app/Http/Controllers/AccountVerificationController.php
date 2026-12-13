<?php

namespace App\Http\Controllers;

use App\Models\AccountEvent;
use App\Models\Activity;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Audit\Audited;
use App\Support\Edition;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * On a self-hosted panel, whoever installed it can verify an account by hand: for a panel that
 * sends no email, or someone whose mail never arrived. It's in that account's history and in the
 * record of the workspace it was done from.
 */
class AccountVerificationController extends Controller
{
    /** @return list<array{id: int, name: string, email: string, createdAt: string|null}> */
    public static function waiting(): array
    {
        return array_values(User::query()->whereNull('email_verified_at')->whereNull('service_for_workspace_id')
            ->latest('id')->limit(50)->get(['id', 'name', 'email', 'created_at'])
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'createdAt' => $user->created_at?->toIso8601String(),
            ])->all());
    }

    #[Audited]
    public function store(Request $request, Workspace $workspace, User $user): RedirectResponse
    {
        $admin = $request->user();
        abort_unless($admin instanceof User && Edition::installAdmin($admin, $workspace), 404);
        abort_if($user->isServiceAccount(), 404);

        if ($user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
            AccountEvent::record($user, 'email.verified_by_admin', ['by' => $admin->name]);
            Activity::record($workspace, 'account.verify', $user->email);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "Verified {$user->email}. They can sign in now."]);

        return back();
    }
}
