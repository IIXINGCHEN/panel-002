<?php

namespace App\Scim;

use App\Models\Activity;
use App\Models\User;
use App\Models\Workspace;
use App\Scim\Models\ScimUser;
use App\Support\Auth\WaysIn;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ScimUsers
{
    /**
     * @param  array<string, mixed>  $body
     */
    public static function create(Workspace $workspace, array $body): ScimUser
    {
        $resource = self::clean($body);
        $core = self::core($resource);

        if (ScimUser::forWorkspace($workspace)->where('user_name_key', ScimUser::key($core['userName']))->exists()) {
            throw ScimException::uniqueness("A user with userName {$core['userName']} is already provisioned in {$workspace->name}.");
        }
        $email = $core['email'] ?? throw ScimException::invalidValue('The user needs an email: a work email in emails, or an email address as userName.');

        $user = User::query()->whereRaw('lower(email) = ?', [mb_strtolower($email)])->first();
        $isMember = $user !== null && $workspace->hasMember($user);
        if (! $isMember) {
            self::requireVerifiedDomain($workspace, $email);
        }
        if ($user !== null && ($other = ScimUser::forWorkspace($workspace)->where('user_id', $user->id)->first()) !== null) {
            throw ScimException::uniqueness("{$email} is already provisioned in {$workspace->name}, with userName {$other->user_name}.");
        }
        if (! $core['active'] && $user !== null && $workspace->owner_id === $user->id) {
            throw new ScimException(403, "{$email} owns {$workspace->name}, so they can't be provisioned as inactive.", 'mutability');
        }
        // An account that never confirmed this address may belong to someone who doesn't own it.
        $unconfirmed = $user !== null && $user->email_verified_at === null;
        if ($unconfirmed && ($user->is_admin || ! self::onVerifiedDomain($workspace, $email))) {
            throw ScimException::uniqueness("{$email} already has a ServerOS account that never confirmed its email, so SCIM can't add it. Ask them to confirm their email, then try again.");
        }

        return DB::transaction(function () use ($workspace, $resource, $core, $email, $user, $isMember, $unconfirmed): ScimUser {
            if ($user !== null && $unconfirmed) {
                // The directory speaks for addresses on a domain the workspace proved. Whoever set the account up loses
                // every way in to it, and the person it's provisioned for gets in with SSO or a password reset.
                WaysIn::clear($user, 'scim', password: true);
                $user->forceFill(['email_verified_at' => now()])->save();
                Activity::system($workspace, 'scim.account_reclaimed', $user->name, meta: ['email' => $user->email]);
            }
            $made = $user === null;
            if ($user === null) {
                $user = new User;
                $user->forceFill([
                    'name' => $core['name'],
                    'email' => mb_strtolower($email),
                    'password' => Str::password(64),
                    'email_verified_at' => now(),
                    'dashboard_design' => User::NEW_ACCOUNT_DASHBOARD,
                ])->save();
            }

            $scim = ScimUser::forWorkspace($workspace)->create([
                'user_id' => $user->id,
                'external_id' => $core['externalId'],
                'user_name' => $core['userName'],
                'active' => $core['active'],
                'created_user' => $made,
                'resource' => $resource,
            ]);
            $scim->setRelation('workspace', $workspace)->setRelation('user', $user);

            if ($isMember) {
                Activity::system($workspace, 'scim.user_link', $user->name, meta: ['email' => $user->email]);
            }
            if ($core['active']) {
                ScimMembership::activate($scim);
            } else {
                ScimMembership::deactivate($scim, 'deactivated');
            }

            return $scim;
        });
    }

    /** @param  array<string, mixed>  $body */
    public static function replace(ScimUser $scim, array $body): ScimUser
    {
        return self::update($scim, self::clean($body));
    }

    /** @param  array<string, mixed>  $body */
    public static function patch(ScimUser $scim, array $body): ScimUser
    {
        $current = $scim->resource ?? [];
        $current = [...$current, 'userName' => $scim->user_name, 'active' => $scim->active];
        if ($scim->external_id !== null) {
            $current['externalId'] = $scim->external_id;
        }

        return self::update($scim, self::clean(ScimPatch::apply($current, $body, ['userName'])));
    }

    public static function delete(ScimUser $scim): void
    {
        ScimMembership::guardOwner($scim, 'delete');

        DB::transaction(function () use ($scim): void {
            ScimMembership::deactivate($scim, 'deleted');
            $groups = $scim->groups()->count();
            $scim->groups()->detach();
            $scim->delete();
            Activity::system($scim->workspace, 'scim.user_delete', $scim->user->name, meta: array_filter(['email' => $scim->user->email, 'groups' => $groups ?: null]));
        });
    }

    /**
     * @param  array<string, mixed>  $resource
     */
    private static function update(ScimUser $scim, array $resource): ScimUser
    {
        $workspace = $scim->workspace;
        $core = self::core($resource);

        if (ScimUser::key($core['userName']) !== $scim->user_name_key
            && ScimUser::forWorkspace($workspace)->where('user_name_key', ScimUser::key($core['userName']))->whereKeyNot($scim->id)->exists()) {
            throw ScimException::uniqueness("Another user here already has userName {$core['userName']}.");
        }
        $leaving = ! $core['active'] && ($scim->active || $workspace->hasMember($scim->user));
        if ($leaving) {
            ScimMembership::guardOwner($scim, 'deactivate');
        }

        $before = self::core(self::clean([...$scim->resource ?? [], 'userName' => $scim->user_name]));

        return DB::transaction(function () use ($scim, $resource, $core, $before, $leaving): ScimUser {
            $scim->fill([
                'user_name' => $core['userName'],
                'external_id' => $core['externalId'],
                'active' => $core['active'],
                'resource' => $resource,
            ])->save();

            $user = $scim->user;
            if ($scim->created_user && $user->name !== $core['name']) {
                $user->forceFill(['name' => $core['name']])->save();
            }
            if ($core['email'] !== null && mb_strtolower($core['email']) !== mb_strtolower($user->email)
                && mb_strtolower($core['email']) !== mb_strtolower((string) $before['email'])) {
                Activity::system($scim->workspace, 'scim.email_kept', $user->name, meta: ['email' => $user->email, 'sent' => $core['email']]);
            }

            if ($core['active']) {
                ScimMembership::activate($scim);
            } elseif ($leaving) {
                ScimMembership::deactivate($scim, 'deactivated');
            }

            return $scim;
        });
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public static function clean(array $body): array
    {
        foreach (array_keys($body) as $key) {
            if (in_array(strtolower($key), ['id', 'meta', 'schemas', 'groups', 'password'], true) || $body[$key] === null || $body[$key] === '') {
                unset($body[$key]);
            }
        }

        foreach ($body as $key => $value) {
            if (! is_array($value) || ! array_is_list($value)) {
                continue;
            }
            $primaries = array_keys(array_filter($value, fn ($item) => is_array($item) && Scim::bool(ScimFilter::get($item, 'primary'), false)));
            foreach (array_slice($primaries, 0, -1) as $i) {
                $body[$key][$i][ScimFilter::key($value[$i], 'primary') ?? 'primary'] = false;
            }
        }

        return $body;
    }

    /**
     * @param  array<string, mixed>  $resource
     * @return array{userName: string, externalId: string|null, active: bool, email: string|null, name: string}
     */
    public static function core(array $resource): array
    {
        $userName = ScimFilter::get($resource, 'userName');
        if (! is_scalar($userName) || trim((string) $userName) === '') {
            throw ScimException::invalidValue('userName is required.');
        }
        $userName = trim((string) $userName);
        if (mb_strlen($userName) > 255) {
            throw ScimException::invalidValue('userName is longer than 255 characters.');
        }

        $externalId = ScimFilter::get($resource, 'externalId');
        $externalId = is_scalar($externalId) && trim((string) $externalId) !== '' ? trim((string) $externalId) : null;

        $email = self::email($resource) ?? (filter_var($userName, FILTER_VALIDATE_EMAIL) !== false ? $userName : null);

        return [
            'userName' => $userName,
            'externalId' => $externalId !== null ? mb_substr($externalId, 0, 255) : null,
            'active' => Scim::bool(ScimFilter::get($resource, 'active'), true),
            'email' => $email,
            'name' => self::name($resource, $email ?? $userName),
        ];
    }

    /** @param  array<string, mixed>  $resource */
    private static function email(array $resource): ?string
    {
        $emails = ScimFilter::get($resource, 'emails');
        if (! is_array($emails)) {
            return null;
        }
        $emails = array_values(array_filter(array_is_list($emails) ? $emails : [$emails], fn ($e) => is_array($e)
            && is_string(ScimFilter::get($e, 'value'))
            && filter_var(trim((string) ScimFilter::get($e, 'value')), FILTER_VALIDATE_EMAIL) !== false));

        $pick = collect($emails)->first(fn (array $e) => Scim::bool(ScimFilter::get($e, 'primary'), false))
            ?? collect($emails)->first(fn (array $e) => strtolower((string) ScimFilter::get($e, 'type')) === 'work')
            ?? ($emails[0] ?? null);

        return $pick === null ? null : trim((string) ScimFilter::get($pick, 'value'));
    }

    /** @param  array<string, mixed>  $resource */
    private static function name(array $resource, string $fallback): string
    {
        $name = ScimFilter::get($resource, 'name');
        $name = is_array($name) ? $name : [];
        $part = fn (string $key): string => is_scalar($v = ScimFilter::get($name, $key)) ? trim((string) $v) : '';
        $display = is_scalar($d = ScimFilter::get($resource, 'displayName')) ? trim((string) $d) : '';

        $full = trim($part('givenName').' '.$part('familyName'));
        $full = $full !== '' ? $full : ($part('formatted') !== '' ? $part('formatted') : $display);
        if ($full === '') {
            $full = str_contains($fallback, '@') ? Str::before($fallback, '@') : $fallback;
        }

        return mb_substr($full, 0, 255);
    }

    private static function onVerifiedDomain(Workspace $workspace, string $email): bool
    {
        return $workspace->emailDomains()->whereNotNull('verified_at')->where('domain', mb_strtolower(Str::afterLast($email, '@')))->exists();
    }

    private static function requireVerifiedDomain(Workspace $workspace, string $email): void
    {
        $domain = mb_strtolower(Str::afterLast($email, '@'));
        $verified = $workspace->emailDomains()->whereNotNull('verified_at')->pluck('domain')->all();
        if (in_array($domain, $verified, true)) {
            return;
        }

        throw ScimException::invalidValue($verified === []
            ? "{$workspace->name} hasn't verified an email domain yet, so SCIM can't add {$email}. Verify your company's domain in Settings › Security first, or invite them."
            : "{$email} isn't on a domain {$workspace->name} has verified (".implode(', ', $verified).'). SCIM can only add people on those domains, or people who are already members.');
    }
}
