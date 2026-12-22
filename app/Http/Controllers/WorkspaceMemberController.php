<?php

namespace App\Http\Controllers;

use App\Enums\WorkspacePermission;
use App\Enums\WorkspaceRole;
use App\Http\Requests\UpdateMemberRoleRequest;
use App\Models\Activity;
use App\Models\McpToken;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceJoinRequest;
use App\Support\Audit\Audited;
use App\Support\Extensions\Extensions;
use App\Support\Workspaces\RoleChoice;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class WorkspaceMemberController extends Controller
{
    public function index(Request $request, Workspace $workspace): Response
    {
        $customRoles = $workspace->hasCustomRoles();
        $extensions = app(Extensions::class);

        $members = $workspace->members()
            ->whereNull('users.service_for_workspace_id')
            ->withCount('passkeys')
            ->orderByRaw('case user_workspace.role when ? then 0 when ? then 1 when ? then 2 else 3 end', ['owner', 'admin', 'member'])
            ->orderBy('name')
            ->get();
        $added = $extensions->memberPropsFor($workspace, array_values($members->map(fn (User $member) => $member->id)->all()));

        $members = $members
            ->map(function (User $member) use ($request, $customRoles, $added): array {
                /** @var Pivot $membership */
                $membership = $member->getRelation('pivot');

                return [
                    'id' => $member->id,
                    'name' => $member->name,
                    'email' => $member->email,
                    'avatar' => $member->avatar,
                    'role' => $membership->getAttribute('role'),
                    'customRoleId' => $customRoles ? $membership->getAttribute('custom_role_id') : null,
                    'twoFactor' => $member->two_factor_confirmed_at !== null || $member->passkeys_count > 0,
                    'joinedAt' => $membership->getAttribute('created_at')?->toIso8601String(),
                    'isYou' => $member->is($request->user()),
                    ...($added[$member->id] ?? []),
                ];
            });

        $invitations = $workspace->invitations()
            ->with('inviter:id,name')
            ->latest()
            ->get()
            ->map(fn (WorkspaceInvitation $invitation) => [
                'id' => $invitation->id,
                'email' => $invitation->email,
                'role' => $invitation->role->value,
                'customRoleId' => $customRoles ? $invitation->custom_role_id : null,
                'invitedBy' => $invitation->inviterName(),
                'expiresAt' => $invitation->expires_at->toIso8601String(),
                'expired' => $invitation->isExpired(),
            ]);

        $canManage = $request->user()->can('manageMembers', $workspace);
        $joinRequests = $canManage ? $workspace->joinRequests()
            ->pending()
            ->with('user:id,name,email,avatar_path')
            ->oldest()
            ->get()
            ->map(fn (WorkspaceJoinRequest $joinRequest) => [
                'id' => $joinRequest->id,
                'name' => $joinRequest->user->name,
                'email' => $joinRequest->user->email,
                'avatar' => $joinRequest->user->avatar,
                'domain' => $joinRequest->domain,
                'askedAt' => $joinRequest->created_at?->toIso8601String(),
            ]) : [];

        return Inertia::render('workspace/settings/Members', [
            'workspace' => $workspace->toPageProps(),
            'members' => $members,
            'serviceAccounts' => WorkspaceServiceAccountController::list($workspace, $request->user()),
            'invitations' => $invitations,
            'roles' => array_map(fn (WorkspaceRole $role) => $role->toPageProps(), WorkspaceRole::cases()),
            'canManageMembers' => $canManage,
            'joinRequests' => $joinRequests,
            'joinRole' => RoleChoice::value($workspace->domain_join_role, $customRoles ? $workspace->domain_join_custom_role_id : null),
            'hasStaffRoles' => $workspace->hasStaffRoles(),
            'hasCustomRoles' => $customRoles,
            'customRoles' => $workspace->customRoles->map->toPageProps(),
            'permissions' => array_map(fn (WorkspacePermission $p) => ['value' => $p->value, 'label' => $p->label()], WorkspacePermission::offered()),
            'requireTwoFactor' => $workspace->require_two_factor,
            ...$extensions->pagePropsFor('workspace/settings/Members', $request, $workspace),
        ]);
    }

    #[Audited]
    public function update(UpdateMemberRoleRequest $request, Workspace $workspace, User $member): HttpResponse
    {
        abort_unless($workspace->hasMember($member), 404);

        $custom = $request->chosenCustomRole();
        $from = $this->roleLabel($workspace, $member);
        $workspace->members()->updateExistingPivot($member->id, [
            'role' => $request->chosenRole()->value,
            'custom_role_id' => $custom?->id,
        ]);
        $label = $custom->name ?? $request->chosenRole()->label();
        Activity::record($workspace, 'member.role', $member->name, meta: array_filter(['role' => $label, 'from' => $from !== $label ? $from : null]));

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$member->name} now has the {$label} role."]);

        return back();
    }

    #[Audited]
    public function destroy(Request $request, Workspace $workspace, User $member): HttpResponse
    {
        abort_unless($workspace->hasMember($member), 404);

        $leaving = $member->is($request->user());

        if (! $leaving) {
            Gate::authorize('manageMembers', $workspace);
        }

        if ($workspace->roleOf($member) === WorkspaceRole::Owner) {
            throw ValidationException::withMessages([
                'member' => $leaving ? 'Owners can’t leave their own workspace.' : 'The owner can’t be removed.',
            ]);
        }
        if (! $leaving && ! $workspace->canGrant($request->user(), $workspace->permissionsOf($member))) {
            throw ValidationException::withMessages(['member' => 'They have access you don’t, so you can’t remove them.']);
        }

        $workspace->members()->detach($member->id);
        McpToken::revokeFor($workspace, $member);
        WorkspaceJoinRequest::blockReturn($workspace, $member, $request->user());
        Activity::record($workspace, $leaving ? 'member.leave' : 'member.remove', $member->name);

        if ($leaving) {
            return Inertia::location(rtrim((string) config('app.url'), '/').route('dashboard', absolute: false));
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => "{$member->name} was removed."]);

        return back();
    }

    /** The role someone has now, by the name people see: a custom role's own, or the built-in one's. */
    private function roleLabel(Workspace $workspace, User $member): ?string
    {
        $pivot = $workspace->members()->whereKey($member->id)->first()?->pivot;
        if (! $pivot instanceof Pivot) {
            return null;
        }
        $custom = $pivot->getAttribute('custom_role_id');
        if ($custom !== null && ($name = $workspace->customRoles()->whereKey($custom)->value('name')) !== null) {
            return (string) $name;
        }

        return WorkspaceRole::tryFrom((string) $pivot->getAttribute('role'))?->label();
    }
}
