<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Analytics;
use Illuminate\Console\Command;

/**
 * Marks an account as ours or a tester's, so reports leave it out
 * (Analytics::isInternal), or takes the mark off. Nothing else about the
 * account changes.
 *
 *   php artisan support:internal                      how many are marked, by note
 *   php artisan support:internal {ulid} --note=tester
 *   php artisan support:internal {ulid} --off
 */
class SupportInternal extends Command
{
    protected $signature = 'support:internal {ulid?* : Account ids (ULID)} {--note= : Why: tester (default) or owner} {--off : Take the mark off}';

    protected $description = 'Mark accounts as internal (left out of reports), or take the mark off';

    public function handle(Analytics $analytics): int
    {
        /** @var list<string> $ulids */
        $ulids = (array) $this->argument('ulid');
        if ($ulids === []) {
            $rows = User::query()->whereNotNull('internal_at')->toBase()
                ->selectRaw('internal_note, count(*) as n')->groupBy('internal_note')->get();
            $this->table(['Note', 'Accounts'], $rows->map(fn ($r) => [$r->internal_note ?? '—', $r->n])->all());

            return self::SUCCESS;
        }

        $off = (bool) $this->option('off');
        $missing = 0;
        foreach ($ulids as $ulid) {
            $user = User::query()->where('ulid', $ulid)->first();
            if ($user === null) {
                $this->error("No account {$ulid}.");
                $missing++;

                continue;
            }
            $user->forceFill([
                'internal_at' => $off ? null : ($user->internal_at ?? now()),
                'internal_note' => $off ? null : mb_substr((string) ($this->option('note') ?: ($user->internal_note ?? 'tester')), 0, 40),
            ])->save();
            $analytics->set($user->ulid, ['is_internal' => Analytics::isInternal($user)]);
            $this->info($ulid.($off ? ' is a normal account again.' : ' is marked internal.'));
        }

        return $missing === 0 ? self::SUCCESS : self::FAILURE;
    }
}
