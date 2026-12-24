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

    $this->actingAs($user)->patchJson('/api/v1/me/profile', ['name' => 'A', 'internal_at' => now()->toIso8601String()]);

    expect($user->refresh()->internal_at)->toBeNull();
});
