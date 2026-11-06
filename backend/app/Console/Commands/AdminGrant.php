<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('railverse:admin {email : Account e-mail} {--revoke : Remove administrator access}')]
#[Description('Grant or revoke administrator access (read-only dataset import status)')]
class AdminGrant extends Command
{
    public function handle(): int
    {
        $user = User::query()->where('email', (string) $this->argument('email'))->first();
        if ($user === null) {
            $this->error('No account with that e-mail.');

            return self::FAILURE;
        }
        $user->forceFill(['is_admin' => ! $this->option('revoke')])->save();
        $this->info($this->option('revoke') ? 'Administrator access revoked.' : 'Administrator access granted.');

        return self::SUCCESS;
    }
}
