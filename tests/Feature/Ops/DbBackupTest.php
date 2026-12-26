<?php

use App\Notifications\OpsBackupFailed;
use App\Support\DbBackupStatus;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

/* The daily copy of the database off the server (23 Dec 2026). mysqldump is faked: it writes the result file. */

beforeEach(function () {
    Cache::flush();
    Notification::fake();
    Storage::fake('backups');
    config(['services.ops.alert_email' => 'ops@creatif.space']);
    // A real client on the machine's PATH: an empty one of ours, never run (Process is faked).
    $this->bin = sys_get_temp_dir().'/cs-bin-'.uniqid();
    mkdir($this->bin);
    file_put_contents($this->bin.'/mysqldump', "#!/bin/sh\n");
    chmod($this->bin.'/mysqldump', 0755);
    $this->path = getenv('PATH');
    putenv('PATH='.$this->bin.':'.$this->path);
});

afterEach(function () {
    putenv('PATH='.$this->path);
    unlink($this->bin.'/mysqldump');
    rmdir($this->bin);
});

/** Run the command as if the app were on MySQL; the test's own connection stays. */
function dbbRun(array $options = []): int
{
    $default = config('database.default');
    config(['database.connections.dbb' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'cs', 'username' => 'cs', 'password' => 'p"w\\d'], 'database.default' => 'dbb']);
    try {
        return Artisan::call('db:backup', $options);
    } finally {
        config(['database.default' => $default]);
    }
}

function dbbDump(string $sql, int $exit = 0, string $error = ''): void
{
    Process::fake(function (PendingProcess $p) use ($sql, $exit, $error) {
        $args = collect($p->command);
        $file = substr((string) $args->first(fn ($a) => str_starts_with($a, '--result-file=')), 14);
        $options = substr((string) $args->first(fn ($a) => str_starts_with($a, '--defaults-extra-file=')), 22);
        test()->seen = ['command' => $args->implode(' '), 'options' => file_get_contents($options), 'mode' => substr(sprintf('%o', fileperms($options)), -3), 'dir' => dirname($file)];
        file_put_contents($file, $sql);

        return Process::result(errorOutput: $error, exitCode: $exit);
    });
}

it('copies the database to the backups disk, compressed, and leaves nothing behind', function () {
    dbbDump($sql = "CREATE TABLE users (id int);\n-- Dump completed on 2026-12-23\n");

    expect(dbbRun())->toBe(0);

    $files = Storage::disk('backups')->allFiles();
    expect($files)->toHaveCount(1)
        ->and($files[0])->toMatch('~^db/\d{4}/\d{2}/\d{4}-\d{2}-\d{2}-\d{6}\.sql\.gz$~')
        ->and(gzdecode((string) Storage::disk('backups')->get($files[0])))->toBe($sql)
        ->and(DbBackupStatus::last())->not->toBeNull()
        ->and(is_dir($this->seen['dir']))->toBeFalse();
    // The password is in a file only we can read, never on the command line.
    expect($this->seen['command'])->not->toContain('p"w')
        ->and($this->seen['options'])->toContain('password="p\\"w\\\\d"')
        ->and($this->seen['mode'])->toBe('600');
    $this->getJson('/api/v1/health')->assertJsonPath('db_backup_last', DbBackupStatus::last()->toIso8601String());
});

it('makes one a day when asked every hour', function () {
    dbbDump("-- Dump completed\n");
    dbbRun(['--if-older' => 23]);
    $this->travel(1)->hours();
    dbbRun(['--if-older' => 23]);
    expect(Storage::disk('backups')->allFiles())->toHaveCount(1);

    $this->travel(23)->hours();
    dbbRun(['--if-older' => 23]);
    expect(Storage::disk('backups')->allFiles())->toHaveCount(2);
});

it('counts a broken dump as a failure and mails the owner once a day', function (string $sql, int $exit) {
    dbbDump($sql, $exit, 'Access denied');

    expect(dbbRun())->toBe(1);
    expect(dbbRun())->toBe(1);

    expect(Storage::disk('backups')->allFiles())->toBe([])
        ->and(DbBackupStatus::last())->toBeNull()
        ->and(is_dir($this->seen['dir']))->toBeFalse();
    Notification::assertSentOnDemandTimes(OpsBackupFailed::class, 1);
})->with(['refused' => ['', 2], 'cut off' => ["CREATE TABLE users (id int);\n", 0]]);

it('removes what a killed run left on the disk', function () {
    $old = sys_get_temp_dir().'/cs-db-killed'.uniqid();
    $running = sys_get_temp_dir().'/cs-db-running'.uniqid();
    foreach ([$old, $running] as $dir) {
        mkdir($dir, 0700);
        file_put_contents($dir.'/db.sql', 'left');
    }
    touch($old, time() - 7200);
    dbbDump("-- Dump completed\n");
    dbbRun();

    expect(is_dir($old))->toBeFalse()->and(is_dir($running))->toBeTrue();
    unlink($running.'/db.sql');
    rmdir($running);
});

it('counts a refused upload as a failure', function () {
    dbbDump("-- Dump completed\n");
    Storage::shouldReceive('disk')->with('backups')->andReturn($disk = Mockery::mock());
    $disk->shouldReceive('writeStream')->andThrow(new RuntimeException('AccessDenied'));

    expect(dbbRun())->toBe(1)
        ->and(DbBackupStatus::last())->toBeNull()
        ->and(is_dir($this->seen['dir']))->toBeFalse();
    Notification::assertSentOnDemandTimes(OpsBackupFailed::class, 1);
});

it('mails the owner from the morning check when no copy was made for 36 hours', function () {
    $env = app()->environment();
    app()['env'] = 'production';
    DbBackupStatus::mark();
    $this->artisan('ops:daily-digest')->assertSuccessful();
    Notification::assertNothingSent();

    $this->travel(37)->hours();
    $this->artisan('ops:daily-digest')->assertSuccessful();
    app()['env'] = $env;
    Notification::assertSentOnDemandTimes(OpsBackupFailed::class, 1);
});

it('does nothing on another kind of database', function () {
    Process::fake();
    config(['database.connections.dbb' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    $default = config('database.default');
    config(['database.default' => 'dbb']);
    $this->artisan('db:backup')->assertSuccessful();
    config(['database.default' => $default]);
    Process::assertNothingRan();
});

/** What `migrate` does first, with the app in this environment. */
function dbbMigrationsStart(string $environment, array $options = []): void
{
    $app = app();
    $before = $app['env'];
    $default = config('database.default');
    config(['database.connections.dbb' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306, 'database' => 'cs', 'username' => 'cs', 'password' => 'x'], 'database.default' => 'dbb']);
    $app['env'] = $environment;
    try {
        event(new MigrationsStarted('up', $options));
    } finally {
        $app['env'] = $before;
        config(['database.default' => $default]);
    }
}

it('copies the database before migrations run in production, however fresh the last copy is', function () {
    dbbDump("-- Dump completed\n");
    dbbRun();
    $this->travel(1)->minutes();

    dbbMigrationsStart('production');

    expect(Storage::disk('backups')->allFiles())->toHaveCount(2);
});

it('stops the migration when the copy fails', function () {
    dbbDump('', 2, 'Access denied');

    expect(fn () => dbbMigrationsStart('production'))->toThrow(RuntimeException::class, 'no migration ran');
});

it('makes no copy outside production or for a dry run', function () {
    dbbDump("-- Dump completed\n");

    dbbMigrationsStart('testing');
    dbbMigrationsStart('staging');
    dbbMigrationsStart('production', ['pretend' => true]);

    expect(Storage::disk('backups')->allFiles())->toBe([]);
});
