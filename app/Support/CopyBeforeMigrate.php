<?php

namespace App\Support;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * A fresh copy of the database off the server (db:backup) before migrations
 * run in production. Laravel fires MigrationsStarted only when there is
 * something to run, so a deploy without a migration makes no extra copy.
 * No copy = no migration: the exception stops `migrate` before the first one.
 */
final class CopyBeforeMigrate
{
    public function __construct(private readonly Application $app) {}

    public function handle(MigrationsStarted $event): void
    {
        if (! $this->app->environment('production') || ($event->options['pretend'] ?? false)) {
            return;
        }
        // A brand-new database: nothing to copy yet, and no cache table to note it in.
        if (! Schema::hasTable('migrations') || DB::table('migrations')->doesntExist()) {
            return;
        }
        if (Artisan::call('db:backup') !== 0) {
            throw new RuntimeException('The database was not copied, so no migration ran. See db.backup_failed in the log.');
        }
    }
}
