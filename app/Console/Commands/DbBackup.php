<?php

namespace App\Console\Commands;

use App\Notifications\OpsBackupFailed;
use App\Support\DbBackupStatus;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

/**
 * A copy of the database off the server, once a day (Rizal 23 Dec 2026).
 * The dumps made at each deploy stay on the same disk as the database.
 *
 * mysqldump → gzip → the private "backups" disk (its own bucket, no public
 * address), then read back and compared. The bucket deletes copies after 30
 * days itself. Runs hourly with --if-older, so a failed day is tried again
 * the next hour; the owner is mailed at most once a day while it fails.
 * GET /api/v1/health shows when the last good copy was made.
 */
class DbBackup extends Command
{
    protected $signature = 'db:backup {--if-older=0 : Only when the last good copy is older than this many hours}';

    protected $description = 'Copy the database to the backups bucket and check the copy';

    /** Where aaPanel keeps the client when it is not on the PATH. */
    private const EXTRA_DIRS = ['/www/server/mysql/bin', '/usr/local/mysql/bin', '/usr/bin'];

    public function handle(): int
    {
        $this->sweep();
        $hours = (int) $this->option('if-older');
        $last = DbBackupStatus::last();
        if ($hours > 0 && $last !== null && $last->isAfter(CarbonImmutable::now()->subHours($hours))) {
            $this->info('The last copy is recent enough.');

            return self::SUCCESS;
        }

        $connection = (string) config('database.default');
        /** @var array<string, mixed> $db */
        $db = (array) config("database.connections.{$connection}");
        if (! in_array($db['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            $this->info('Not a MySQL database: nothing to copy.');

            return self::SUCCESS;
        }

        $dir = sys_get_temp_dir().'/cs-db-'.Str::random(16);
        try {
            if (! mkdir($dir, 0700)) {
                throw new RuntimeException('No temporary folder.');
            }
            $gz = $this->dump($db, $dir);
            $key = 'db/'.CarbonImmutable::now('UTC')->format('Y/m/Y-m-d-His').'.sql.gz';
            $this->store($gz, $key);
            DbBackupStatus::mark();
            $this->info("Copied {$key} (".(int) filesize($gz).' bytes).');

            return self::SUCCESS;
        } catch (Throwable $e) {
            // Never the command line or the options file: the reason only.
            $why = Str::limit($e->getMessage(), 300);
            Log::error('db.backup_failed', ['error' => $why]);
            $this->error('Backup failed: '.$why);
            if (Cache::add('db-backup:alerted', 1, now()->addDay())) {
                try {
                    Notification::route('mail', (string) config('services.ops.alert_email'))->notify(new OpsBackupFailed($last));
                } catch (Throwable $mail) {
                    // Not sent: the next hour tries again.
                    Cache::forget('db-backup:alerted');
                    Log::error('db.backup_alert_failed', ['error' => Str::limit($mail->getMessage(), 300)]);
                }
            }

            return self::FAILURE;
        } finally {
            $this->clear($dir);
        }
    }

    /** A killed run can't clean up: its dump and options file must not stay on the disk. */
    private function sweep(): void
    {
        foreach (glob(sys_get_temp_dir().'/cs-db-*', GLOB_ONLYDIR) ?: [] as $old) {
            if ((int) @filemtime($old) < time() - 2700) {
                $this->clear($old);
            }
        }
    }

    private function clear(string $dir): void
    {
        foreach (glob($dir.'/*') ?: [] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($dir);
    }

    /**
     * @param  array<string, mixed>  $db
     * @return string the gzip file's path
     */
    private function dump(array $db, string $dir): string
    {
        $finder = new ExecutableFinder;
        $bin = $finder->find('mysqldump', null, self::EXTRA_DIRS) ?? $finder->find('mariadb-dump', null, self::EXTRA_DIRS);
        if ($bin === null) {
            throw new RuntimeException('mysqldump was not found.');
        }

        // The password goes in a file only we can read, not on the command line.
        $options = $dir.'/client.cnf';
        $quote = fn (string $v): string => '"'.addcslashes($v, '\\"').'"';
        $lines = ['[client]', 'user='.$quote((string) ($db['username'] ?? '')), 'password='.$quote((string) ($db['password'] ?? ''))];
        if (($db['unix_socket'] ?? '') !== '') {
            $lines[] = 'socket='.$quote((string) $db['unix_socket']);
        } else {
            $lines[] = 'host='.$quote((string) ($db['host'] ?? '127.0.0.1'));
            $lines[] = 'port='.(int) ($db['port'] ?? 3306);
        }
        touch($options);
        chmod($options, 0600);
        file_put_contents($options, implode("\n", $lines)."\n");

        $sql = $dir.'/db.sql';
        $run = Process::timeout(900)->run([
            $bin, '--defaults-extra-file='.$options, '--single-transaction', '--quick', '--no-tablespaces', '--triggers',
            '--default-character-set=utf8mb4', '--result-file='.$sql, (string) ($db['database'] ?? ''),
        ]);
        if (! $run->successful()) {
            throw new RuntimeException('mysqldump: '.trim($run->errorOutput()));
        }
        // mysqldump ends a complete file with this line.
        $tail = is_file($sql) ? (string) file_get_contents($sql, false, null, max(0, (int) filesize($sql) - 200)) : '';
        if (! str_contains($tail, 'Dump completed')) {
            throw new RuntimeException('The dump is not complete.');
        }

        $gz = $sql.'.gz';
        $in = fopen($sql, 'rb');
        $out = gzopen($gz, 'wb6');
        if ($in === false || $out === false) {
            throw new RuntimeException('The dump could not be compressed.');
        }
        while (! feof($in)) {
            $chunk = (string) fread($in, 1 << 20);
            if (gzwrite($out, $chunk) !== strlen($chunk)) {
                throw new RuntimeException('The dump could not be compressed.');
            }
        }
        fclose($in);
        gzclose($out);
        // gzclose() doesn't say when the disk was full: open the file again and compare.
        $check = gzopen($gz, 'rb');
        if ($check === false) {
            throw new RuntimeException('The dump could not be compressed.');
        }
        $hash = hash_init('sha256');
        while (! gzeof($check)) {
            $chunk = gzread($check, 1 << 20);
            if ($chunk === false || $chunk === '') {
                break;
            }
            hash_update($hash, $chunk);
        }
        gzclose($check);
        if (hash_final($hash) !== hash_file('sha256', $sql)) {
            throw new RuntimeException('The compressed dump is not complete.');
        }
        unlink($sql);

        return $gz;
    }

    private function store(string $file, string $key): void
    {
        $disk = Storage::disk('backups');
        $stream = fopen($file, 'rb');
        if ($stream === false) {
            throw new RuntimeException('The compressed dump could not be read.');
        }
        try {
            $disk->writeStream($key, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        // Read it back: a copy nobody can open is no copy.
        $back = $disk->readStream($key);
        if (! is_resource($back)) {
            throw new RuntimeException('The copy could not be read back.');
        }
        $hash = hash_init('sha256');
        hash_update_stream($hash, $back);
        fclose($back);
        if (hash_final($hash) !== hash_file('sha256', $file)) {
            throw new RuntimeException('The copy differs from the dump.');
        }
    }
}
