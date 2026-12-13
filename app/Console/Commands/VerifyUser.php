<?php

namespace App\Console\Commands;

use App\Models\AccountEvent;
use App\Models\User;
use Illuminate\Console\Command;

class VerifyUser extends Command
{
    protected $signature = 'user:verify {email : The account to verify}';

    protected $description = 'Verify an account’s email by hand, for a panel that sends no email';

    public function handle(): int
    {
        $email = $this->argument('email');
        $email = strtolower(trim(is_string($email) ? $email : ''));
        $user = User::query()->whereRaw('lower(email) = ?', [$email])->whereNull('service_for_workspace_id')->orderBy('id')->first();
        if ($user === null) {
            $this->error("No account uses {$email}. They need to sign up first.");

            return self::FAILURE;
        }
        if ($user->email_verified_at !== null) {
            $this->info("{$user->email} is already verified.");

            return self::SUCCESS;
        }

        $user->forceFill(['email_verified_at' => now()])->save();
        AccountEvent::record($user, 'email.verified_by_admin', ['by' => 'the command line']);
        $this->info("Verified {$user->email}. They can sign in now.");

        return self::SUCCESS;
    }
}
