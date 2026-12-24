<?php

use App\Models\User;
use App\Services\Analytics;

/* users.internal_at: our own and the testers' accounts stay out of reports. */

it('marks an account, leaves it out of the signup report, and takes the mark off', function () {
    $tester = User::factory()->create(['is_staff' => false]);
    User::factory()->create(['is_staff' => false]);
    expect(Analytics::isInternal($tester))->toBeFalse();

    $this->artisan('support:internal', ['ulid' => [$tester->ulid]])->assertSuccessful();
    $tester->refresh();
    expect(Analytics::isInternal($tester))->toBeTrue()
        ->and($tester->internal_note)->toBe('tester');

    $this->artisan('support:signups', ['--days' => 1])->expectsOutputToContain('Internal accounts left out: 1.')->assertSuccessful();

    $this->artisan('support:internal', ['ulid' => [$tester->ulid], '--off' => true])->assertSuccessful();
    expect(Analytics::isInternal($tester->refresh()))->toBeFalse();
});

it('says when an account does not exist, and marks nothing by itself', function () {
    User::factory()->create();

    $this->artisan('support:internal', ['ulid' => ['01M00000000000000000000000']])->assertFailed();
    expect(User::query()->whereNotNull('internal_at')->count())->toBe(0);
});

it('never lets an account mark itself', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->patchJson('/api/v1/me/profile', ['name' => 'A', 'internal_at' => now()->toIso8601String()])->assertOk();

    expect($user->refresh()->internal_at)->toBeNull();
});

it('is about reports only: the emails stay', function () {
    $user = User::factory()->create(['is_staff' => false]);
    $user->forceFill(['internal_at' => now(), 'internal_note' => 'owner'])->save();

    expect(Analytics::isInternal($user))->toBeTrue()
        ->and(Analytics::skipsLifecycleEmail($user))->toBeFalse();
});

it('marks the listed accounts when it runs, also a second time, and no others', function () {
    $listed = User::factory()->create(['is_staff' => false]);
    $other = User::factory()->create(['is_staff' => false]);
    $path = collect(glob(database_path('migrations/*_users_internal_at.php')))->first();
    $source = (string) file_get_contents($path);
    // The same migration with this test's account in the list.
    preg_match('/[a-f0-9]{64}/', $source, $m);
    $copy = tempnam(sys_get_temp_dir(), 'mig').'.php';
    file_put_contents($copy, str_replace($m[0], hash('sha256', $listed->ulid), $source));
    $migration = require $copy;

    $migration->up();
    $migration->up();
    unlink($copy);

    expect($listed->refresh()->internal_note)->toBe('tester')
        ->and($other->refresh()->internal_at)->toBeNull();
});
