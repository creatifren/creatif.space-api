<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** When the last good copy of the database left the server (db:backup). A time only. */
final class DbBackupStatus
{
    public const KEY = 'db-backup:last';

    public static function mark(): void
    {
        Cache::forever(self::KEY, now()->getTimestamp());
        Cache::forget('db-backup:alerted');
    }

    public static function last(): ?CarbonImmutable
    {
        try {
            $at = Cache::get(self::KEY);
        } catch (Throwable) {
            return null;
        }

        return is_int($at) ? CarbonImmutable::createFromTimestamp($at, 'UTC') : null;
    }
}
