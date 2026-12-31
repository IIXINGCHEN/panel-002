<?php

namespace App\Http\Requests\Settings;

use App\Concerns\PasswordValidationRules;
use App\Models\User;
use App\Support\Edition;
use App\Support\Extensions\Extensions;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ProfileDeleteRequest extends FormRequest
{
    use PasswordValidationRules;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var User $user */
        $user = $this->user();

        return $user->password_set_at !== null
            ? ['password' => $this->currentPasswordRules()]
            : ['confirmation' => ['required', 'string', Rule::in([$user->email])]];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'confirmation.required' => 'Type your email to confirm.',
            'confirmation.in' => 'That doesn’t match your email.',
        ];
    }

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            /** @var User $user */
            $user = $this->user();
            $shared = self::sharedWorkspaces($user);
            if ($shared !== []) {
                $validator->errors()->add('account', 'You own '.implode(', ', $shared).', which other people are in. Delete it, or ask us to hand it over, before you delete your account.');
            }
            $rented = self::rentedServers($user);
            if ($rented !== []) {
                $validator->errors()->add('account', __('You still rent servers here: :names. Delete them first.', ['names' => implode(', ', $rented)]));
            }
            if (self::onlyAdmin($user)) {
                $validator->errors()->add('account', 'You’re the only admin of this install, and nobody could update it or change its backups after you. Make someone else an admin first: run “serveros-panel artisan admin:grant their@email.com” on the server.');
            }
        }];
    }

    /** Whether a self-hosted install other people use would be left with nobody to run it. */
    private static function onlyAdmin(User $user): bool
    {
        $others = fn () => User::query()->whereKeyNot($user->id)->whereNull('service_for_workspace_id');

        return Edition::selfHosted()
            && ($user->is_admin || $user->id === Edition::installer())
            && $others()->exists()
            && $others()->where(fn ($q) => $q->where('is_admin', true)->orWhere('id', Edition::installer()))->doesntExist();
    }

    /** @return list<string> */
    public static function rentedServers(User $user): array
    {
        $extensions = app(Extensions::class);
        $names = [];
        foreach ($user->ownedWorkspaces()->orderBy('name')->get() as $workspace) {
            $names = [...$names, ...$extensions->rentedServers($workspace)];
        }

        return $names;
    }

    /** @return list<string> */
    public static function sharedWorkspaces(User $user): array
    {
        $names = [];
        foreach ($user->ownedWorkspaces()->whereHas('members', fn ($q) => $q->whereKeyNot($user->id))->orderBy('name')->get() as $workspace) {
            $names[] = $workspace->name;
        }

        return $names;
    }
}
