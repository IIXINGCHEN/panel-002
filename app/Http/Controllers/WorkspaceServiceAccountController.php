<?php

namespace App\Http\Controllers;

use App\Enums\WorkspacePermission;
use App\Enums\WorkspaceRole;
use App\Mcp\Scopes;
use App\Models\Activity;
use App\Models\McpToken;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Audit\Audited;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Service accounts: members that aren't people, for CI, scripts and other tools. One has a name,
 * a role and its own API keys, and shows by its name in the record. It never signs in, so it has
 * no email to verify and no password anyone knows, and a workspace's two-factor rule doesn't
 * apply to it. Removing it revokes its keys.
 */
class WorkspaceServiceAccountController extends Controller
{
    public const int MAX = 20;

    public const int MAX_KEYS = 5;

    /** @return list<array{id: int, name: string, role: string, keys: int, lastUsed: string|null, createdAt: string|null, canManage: bool}> */
    public static function list(Workspace $workspace, User $viewer): array
    {
        $accounts = $workspace->members()->whereNotNull('users.service_for_workspace_id')->orderBy('name')->get();
        $keys = McpToken::query()->where('workspace_id', $workspace->id)->whereIn('user_id', $accounts->pluck('id'))
            ->where('audience', McpToken::API)->active()
            ->groupBy('user_id')->select('user_id', DB::raw('count(*) as n'), DB::raw('max(last_used_at) as used'))
            ->get()->keyBy('user_id');

        return array_values($accounts->map(fn (User $account) => [
            'id' => $account->id,
            'name' => $account->name,
            'role' => (string) $account->getRelation('pivot')->getAttribute('role'),
            'keys' => (int) ($keys[$account->id]->n ?? 0),
            'lastUsed' => isset($keys[$account->id]->used) ? (string) $keys[$account->id]->used : null,
            'createdAt' => $account->created_at?->toIso8601String(),
            'canManage' => $workspace->canGrant($viewer, $workspace->permissionsOf($account)),
        ])->all());
    }

    #[Audited]
    public function store(Request $request, Workspace $workspace): RedirectResponse
    {
        Gate::authorize('manageMembers', $workspace);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'role' => ['required', Rule::in([WorkspaceRole::Admin->value, WorkspaceRole::Member->value, WorkspaceRole::Viewer->value])],
        ]);
        $role = WorkspaceRole::from($data['role']);
        if (! $workspace->canGrant($request->user(), Workspace::permissionsFor($role, null))) {
            throw ValidationException::withMessages(['role' => 'That role can do more than yours, so you can’t give it.']);
        }
        if ($workspace->members()->whereNotNull('users.service_for_workspace_id')->count() >= self::MAX) {
            throw ValidationException::withMessages(['name' => 'A workspace can have '.self::MAX.' service accounts.']);
        }

        $account = DB::transaction(function () use ($workspace, $data, $role) {
            $account = User::query()->forceCreate([
                'name' => trim($data['name']),
                // Never delivered: .invalid is a name no mail server answers for.
                'email' => 'service-'.Str::lower(Str::random(20)).'@service.invalid',
                'password' => Hash::make(Str::random(64)),
                'email_verified_at' => now(),
                'service_for_workspace_id' => $workspace->id,
            ]);
            $workspace->members()->attach($account->id, ['role' => $role->value]);

            return $account;
        });
        Activity::record($workspace, 'member.service_add', $account->name, meta: ['role' => $role->label()]);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Added the service account {$account->name}. Make it a key to use it."]);

        return back();
    }

    /** A key for the account, shown once. Read or read and write: running commands needs a person who signed in with two-factor. */
    #[Audited]
    public function storeKey(Request $request, Workspace $workspace, User $account): JsonResponse
    {
        Gate::authorize('manageMembers', $workspace);
        $this->ensureOwn($workspace, $account);
        $this->ensureWithin($request, $workspace, $account);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'access' => ['required', Rule::in(['read', 'write'])],
        ]);
        if ($data['access'] !== 'read' && ! $workspace->allows($request->user(), WorkspacePermission::ManageMachines)) {
            return response()->json(['errors' => ['access' => ['Your role can only make read-only keys.']]], 422);
        }
        $count = McpToken::query()->where('workspace_id', $workspace->id)->where('user_id', $account->id)
            ->where('audience', McpToken::API)->active()->count();
        if ($count >= self::MAX_KEYS) {
            return response()->json(['errors' => ['name' => ["{$account->name} has ".self::MAX_KEYS.' keys. Revoke one first.']]], 422);
        }

        $scopes = $data['access'] === 'read' ? [Scopes::READ] : [Scopes::READ, Scopes::WRITE];
        [$key, $secret] = McpToken::issueKey($workspace, $account, trim($data['name']), $scopes, McpToken::API);
        Activity::record($workspace, 'api.key_create', $key->name, meta: ['scopes' => $key->scopes, 'service_account' => $account->name]);

        return response()->json(['id' => $key->id, 'secret' => $secret, 'scopes' => $key->scopes], 201);
    }

    #[Audited]
    public function destroy(Request $request, Workspace $workspace, User $account): RedirectResponse
    {
        Gate::authorize('manageMembers', $workspace);
        $this->ensureOwn($workspace, $account);
        $this->ensureWithin($request, $workspace, $account);

        DB::transaction(function () use ($workspace, $account) {
            McpToken::query()->where('user_id', $account->id)->whereNull('revoked_at')->get()->each->revoke();
            $workspace->members()->detach($account->id);
            $account->delete();
        });
        Activity::record($workspace, 'member.service_remove', $account->name);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Removed {$account->name} and revoked its keys."]);

        return back();
    }

    private function ensureOwn(Workspace $workspace, User $account): void
    {
        abort_unless($account->service_for_workspace_id === $workspace->id, 404);
    }

    /** A key acts with the account's role, so whoever makes one, or removes the account, needs everything that role can do. */
    private function ensureWithin(Request $request, Workspace $workspace, User $account): void
    {
        abort_unless($workspace->canGrant($request->user(), $workspace->permissionsOf($account)), 403, 'This service account has access you don’t, so you can’t manage it.');
    }
}
