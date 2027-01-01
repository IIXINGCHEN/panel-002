<?php

namespace App\Models;

use App\Support\Auth\SessionCutoff;
use App\Support\AvatarIcons;
use App\Support\Edition;
use App\Support\Push\PushDevices;
use App\Support\Widgets\WidgetDevices;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Appends;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

/**
 * @property array<string, string>|null $signup_source
 * @property int $id
 * @property CarbonImmutable|null $password_set_at
 * @property string $name
 * @property string $email
 * @property string|null $avatar_path
 * @property-read string|null $avatar
 * @property CarbonImmutable|null $email_verified_at
 * @property string $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property CarbonImmutable|null $two_factor_confirmed_at
 * @property CarbonImmutable|null $early_access_at
 * @property string|null $locale
 * @property string|null $nav_layout
 * @property string|null $dashboard_design
 * @property CarbonImmutable|null $moved_to_new_dashboard_at
 * @property string|null $appearance
 * @property int $appearance_version
 * @property bool $blur_ips
 * @property CarbonImmutable|null $marketing_emails_at when they said yes to ServerOS's emails about updates and offers
 * @property CarbonImmutable|null $mcp_terms_accepted_at
 * @property CarbonImmutable|null $trial_used_at
 * @property bool $is_admin
 * @property int|null $service_for_workspace_id
 * @property int|null $last_workspace_id
 * @property CarbonImmutable|null $suspended_at
 * @property string|null $suspended_reason
 * @property string|null $remember_token
 * @property int|null $sessions_ended_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Membership $pivot
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'avatar_path', 'last_workspace_id'])]
#[Appends(['avatar'])]
class User extends Authenticatable implements MustVerifyEmail, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * The dashboard a new account starts on. 'classic' is the one from before the new brand (ClassicDashboard),
     * and null the original from before ServerOS 4, which older accounts keep until they switch.
     */
    public const NEW_ACCOUNT_DASHBOARD = 'new';

    protected static function booted(): void
    {
        static::created(fn (User $user) => Edition::signedUp($user));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password_set_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'early_access_at' => 'datetime',
            'mcp_terms_accepted_at' => 'datetime',
            'trial_used_at' => 'datetime',
            'changelog_seen_at' => 'datetime',
            'is_admin' => 'boolean',
            'blur_ips' => 'boolean',
            'marketing_emails_at' => 'datetime',
            'suspended_at' => 'datetime',
            'moved_to_new_dashboard_at' => 'datetime',
            'signup_source' => 'array',
            'sessions_ended_at' => 'integer',
            'appearance_version' => 'integer',
        ];
    }

    /**
     * Their own picture, or one of our robots until they have one.
     *
     * @return Attribute<string|null, never>
     */
    protected function avatar(): Attribute
    {
        return Attribute::get(fn () => match (true) {
            $this->avatar_path !== null => Storage::disk('public')->url($this->avatar_path),
            $this->exists => asset('images/avatars/'.AvatarIcons::robotFor($this->id).'.png'),
            default => null,
        });
    }

    /** A member of one workspace that isn't a person: it never signs in, and acts only through its API keys. */
    public function isServiceAccount(): bool
    {
        return $this->service_for_workspace_id !== null;
    }

    /**
     * @return BelongsToMany<Workspace, $this, Membership>
     */
    public function workspaces(): BelongsToMany
    {
        return $this->belongsToMany(Workspace::class)
            ->using(Membership::class)
            ->withPivot('role', 'pinned_at')
            ->withTimestamps();
    }

    /** @return HasMany<Workspace, $this> */
    public function ownedWorkspaces(): HasMany
    {
        return $this->hasMany(Workspace::class, 'owner_id');
    }

    /** @return HasMany<SocialAccount, $this> */
    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    /** @return HasMany<UserNote, $this> */
    public function staffNotes(): HasMany
    {
        return $this->hasMany(UserNote::class);
    }

    /** The workspace they had open last, or the first one they joined. */
    public function defaultWorkspace(): ?Workspace
    {
        $last = $this->last_workspace_id === null ? null : $this->workspaces()->find($this->last_workspace_id);

        return $last ?? $this->workspaces()
            ->orderBy('user_workspace.created_at')
            ->orderBy('user_workspace.id')
            ->first();
    }

    public function rememberWorkspace(Workspace $workspace): void
    {
        if ($this->last_workspace_id === $workspace->id) {
            return;
        }

        static::query()->whereKey($this->id)->toBase()->update(['last_workspace_id' => $workspace->id]);
        $this->setAttribute('last_workspace_id', $workspace->id)->syncOriginalAttribute('last_workspace_id');
    }

    public function signOutEverywhere(): void
    {
        DB::table(config('session.table', 'sessions'))->where('user_id', $this->id)->delete();
        PushDevices::forgetAll($this);
        WidgetDevices::forgetAll($this);
        // Session rows only exist with the database driver: the cutoff turns the rest away (see SessionCutoff).
        $this->forceFill(['remember_token' => Str::random(60), 'sessions_ended_at' => SessionCutoff::now()])->saveQuietly();
    }
}
