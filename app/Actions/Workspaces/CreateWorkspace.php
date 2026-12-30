<?php

namespace App\Actions\Workspaces;

use App\Events\WorkspaceCreated;
use App\Models\Activity;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Audit\AuditContext;
use App\Support\Edition;
use App\Support\Extensions\TrialCards;
use App\Support\WorkspaceSlugs;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CreateWorkspace
{
    public function __construct(private WorkspaceSlugs $slugs) {}

    public function create(User $owner, ?string $slug = null, ?string $name = null): Workspace
    {
        $chosen = filled($slug);
        $slug = $chosen ? $slug : $this->slugs->generate($name ?? $owner->name, $owner->email);
        $trial = self::getsTrial($owner);

        $workspace = new Workspace([
            'name' => $name ?? Str::headline($slug),
            'slug' => $slug,
            'trial_ends_at' => $trial ? now()->addDays(Workspace::TRIAL_DAYS) : null,
        ]);
        $actor = Auth::user();
        $selfMade = $actor === null || $actor->getAuthIdentifier() === $owner->id;
        // A person's first workspace gets the welcome steps. On the hosted edition with trials on, that's
        // the one their trial starts in (so one made after deleting the rest doesn't start them again).
        $first = Edition::selfHosted() || ! self::trialsOffered()
            ? Workspace::query()->where('owner_id', $owner->id)->doesntExist()
            : $trial;
        $workspace->onboarded_at = $first && $selfMade ? null : now();
        if ($trial && $selfMade) {
            app(TrialCards::class)->assign($owner, $workspace);
        }
        $workspace->owner()->associate($owner);
        $this->save($workspace, fn (): ?string => $chosen ? null : $this->slugs->generate($name ?? $owner->name, $owner->email));

        if ($trial) {
            $owner->forceFill(['trial_used_at' => now()])->saveQuietly();
        }

        $workspace->members()->attach($owner, ['role' => 'owner']);
        if (request()->user() === null || AuditContext::isRequestUser($owner)) {
            Activity::record($workspace, 'workspace.create', $workspace->name, user: $owner);
        } else {
            Activity::system($workspace, 'workspace.create', $workspace->name);
        }

        event(new WorkspaceCreated($workspace, $owner));

        return $workspace->refresh();
    }

    /**
     * Someone else can take the address between picking it and saving. One we
     * picked is picked again; one the person chose is theirs to change.
     *
     * @param  Closure(): (string|null)  $another
     */
    private function save(Workspace $workspace, Closure $another): void
    {
        for ($try = 1; ; $try++) {
            try {
                // Its own transaction, so a failed try doesn't end the caller's.
                DB::transaction(fn () => $workspace->save());

                return;
            } catch (UniqueConstraintViolationException $e) {
                $slug = $try < 4 ? $another() : null;
                if ($slug === null) {
                    throw $e;
                }
                $workspace->slug = $slug;
            }
        }
    }

    public static function getsTrial(User $owner): bool
    {
        return self::trialsOffered() && $owner->trial_used_at === null && ! Edition::selfHosted();
    }

    /**
     * Whether new workspaces start a trial at all. On unless whoever bills the panel turns it off
     * (`serveros.trials`), as a hosted edition with a free tier does.
     */
    public static function trialsOffered(): bool
    {
        return (bool) config('serveros.trials', true);
    }
}
