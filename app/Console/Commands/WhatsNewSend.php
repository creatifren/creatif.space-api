<?php

namespace App\Console\Commands;

use App\Enums\UserStatus;
use App\Models\User;
use App\Notifications\WhatsNewMail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * v1.32 step 3: email "Creatif Space got simpler" once to every active
 * account made before the new app went out. Dry run by default; --send
 * sends. Once per account (a cache claim), so running it twice is safe.
 */
class WhatsNewSend extends Command
{
    protected $signature = 'cs:whats-new {--send : Send (default lists who would get it)} {--before= : Only accounts made before this date (Y-m-d), default today}';

    protected $description = 'Email the one-time What\'s new to existing users (v1.32)';

    public function handle(): int
    {
        $before = (string) ($this->option('before') ?: now()->toDateString());
        $send = (bool) $this->option('send');
        $count = 0;

        User::query()
            ->where('status', UserStatus::Active->value)
            ->whereNotNull('email_verified_at')
            ->where('created_at', '<', $before.' 00:00:00')
            ->orderBy('id')
            ->each(function (User $user) use ($send, &$count): void {
                if (! $send) {
                    $count++;

                    return;
                }
                if (! Cache::add('whats-new-mail:v132:'.$user->id, 1, now()->addYear())) {
                    return;
                }
                try {
                    $user->notify(new WhatsNewMail);
                    $count++;
                } catch (Throwable $e) {
                    $this->warn("{$user->id}: {$e->getMessage()}");
                }
            });

        $this->info(($send ? 'Sent to ' : 'Would send to ').$count.' account(s) made before '.$before.'.');

        return self::SUCCESS;
    }
}
