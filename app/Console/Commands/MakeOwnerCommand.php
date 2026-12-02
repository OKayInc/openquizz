<?php

namespace App\Console\Commands;

use App\Domain\Identity\AccountRules;
use App\Domain\Identity\AuditLog;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class MakeOwnerCommand extends Command
{
    protected $signature = 'trivia:make-owner {email : Existing verified account}';

    protected $description = 'Grant system-owner authority to an existing verified account';

    public function handle(): int
    {
        $email = AccountRules::email($this->argument('email'));
        $result = DB::transaction(function () use ($email): bool {
            $user = User::where('email', $email)->lockForUpdate()->first();
            if (! $user || ! $user->hasVerifiedEmail()) {
                return false;
            }

            if (! $user->is_system_owner) {
                $user->forceFill(['is_system_owner' => true])->save();
                AuditLog::record('system.owner_granted', subject: $user);
            }

            return true;
        });

        if (! $result) {
            $this->error('Register and verify this account before granting owner authority.');

            return self::FAILURE;
        }

        $this->info('System-owner authority is enabled for this account.');

        return self::SUCCESS;
    }
}
