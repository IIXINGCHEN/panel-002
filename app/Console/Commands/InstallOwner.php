<?php

namespace App\Console\Commands;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Workspaces\CreateWorkspace;
use App\Concerns\ProfileValidationRules;
use App\Console\Commands\Concerns\TakesPassword;
use App\Models\User;
use App\Support\Console\PasswordInput;
use App\Support\Edition;
use App\Support\Install\Installer;
use App\Support\WorkspaceSlugs;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class InstallOwner extends Command
{
    use ProfileValidationRules, TakesPassword;

    /** The exit code when the install has its owner already, so running it twice is safe to script. */
    public const ALREADY_SET_UP = 3;

    protected $signature = 'install:owner
        {--email= : The owner’s email address, which they sign in with}
        {--name= : The owner’s name}
        {--workspace= : What to call their first workspace (their name, when left out)}';

    protected $description = 'Set up a self-hosted install without the web installer: its owner and their first workspace, the password read from standard input';

    public function handle(Installer $installer, PasswordInput $input, WorkspaceSlugs $slugs, CreateWorkspace $createWorkspace): int
    {
        if (! Edition::selfHosted()) {
            $this->error('Only a self-hosted install is set up this way.');

            return self::FAILURE;
        }

        if ($installer->isSetUp() || User::query()->exists()) {
            $this->error('This install is set up already. Change a password with: '.self::artisan().' user:password <email>');

            return self::ALREADY_SET_UP;
        }

        $email = $this->option('email');
        $name = $this->option('name');
        $workspace = $this->option('workspace');
        $validator = Validator::make([
            'email' => is_string($email) ? Str::lower(trim($email)) : null,
            'name' => is_string($name) ? trim($name) : null,
            'workspace' => is_string($workspace) && trim($workspace) !== '' ? trim($workspace) : null,
        ], [
            ...$this->profileRules(),
            'workspace' => ['nullable', 'string', 'max:64'],
        ], [], ['workspace' => 'workspace name']);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }
            $this->line('Give both: '.self::artisan().' install:owner --email=you@example.com --name="Your Name"');

            return self::FAILURE;
        }

        $password = $this->password($input);
        if ($password === null) {
            return self::PASSWORD_REFUSED;
        }

        /** @var array{email: string, name: string, workspace: string|null} $owner */
        $owner = $validator->validated();
        $installer->ensureAppKey();

        // The same lock as the first sign-up, so the two can't both make an owner.
        $user = Cache::lock(CreateNewUser::FIRST_OWNER_LOCK, 30)->block(15, fn (): ?User => DB::transaction(function () use ($owner, $password, $slugs, $createWorkspace): ?User {
            if (User::query()->exists()) {
                return null;
            }

            $user = User::create(['name' => $owner['name'], 'email' => $owner['email'], 'password' => $password]);
            $user->forceFill(['email_verified_at' => now(), 'password_set_at' => now(), 'dashboard_design' => User::NEW_ACCOUNT_DASHBOARD])->save();
            $createWorkspace->create(
                $user,
                $owner['workspace'] === null ? null : $slugs->generate($owner['workspace'], $owner['email']),
                $owner['workspace'],
            );

            return $user;
        }));
        if ($user === null) {
            $this->error('This install is set up already. Change a password with: '.self::artisan().' user:password <email>');

            return self::ALREADY_SET_UP;
        }

        $installer->markSetUp();
        // Workers started before now still think the install isn't set up.
        rescue(fn () => Artisan::call('queue:restart'), report: false);

        $this->info("{$user->email} owns this install. Sign in at ".rtrim((string) config('app.url'), '/').'/login');

        return self::SUCCESS;
    }

    private static function artisan(): string
    {
        return Installer::docker() ? 'serveros-panel artisan' : 'php artisan';
    }
}
