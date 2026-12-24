<?php

use App\Models\User;

/*
 * 24 Dec 2026: every setting the app shows is saved for real. Each value is
 * sent the way the app sends it, then read back with a fresh GET as a freshly
 * loaded user (what a page reload does).
 */

it('keeps every setting after a reload', function (string $url, array $values) {
    // fresh(): with the database's own defaults, as a signed-in user has them.
    $user = User::factory()->create()->fresh();

    foreach ($values as $key => $value) {
        $before = $this->actingAs($user)->getJson($url)->assertOk()->json("data.{$key}");
        expect($before)->not->toBe($value, "{$key} already has the value, so this proves nothing");

        $this->patchJson($url, [$key => $value])->assertOk();

        $user = User::query()->findOrFail($user->id);
        expect($this->actingAs($user)->getJson($url)->assertOk()->json("data.{$key}"))->toEqual($value, $key);
    }

    // And none of them was lost to a later one.
    $all = $this->getJson($url)->json('data');
    foreach ($values as $key => $value) {
        expect($all[$key])->toEqual($value, $key);
    }
})->with([
    'post settings' => ['/api/v1/me/social-settings', [
        'timetable' => [['day' => 2, 'time' => '09:30']],
        'approval_default' => false,
        'remind_approver' => false,
        'first_comment' => true,
        'saved_replies' => ['Thank you!'],
        'hashtag_sets' => [['id' => 'hs_1', 'name' => 'Launch', 'tags' => ['#one', '#two'], 'client_id' => null]],
        'saved_captions' => [['id' => 'sc_1', 'name' => 'Sign-off', 'text' => 'See you there.', 'label_id' => null]],
        'reply_style' => ['tone' => 'casual', 'address' => 'by_name', 'emoji' => 'off', 'examples' => ['Hi!']],
        'caption_style' => ['tone' => 'casual', 'emoji' => 'off', 'hashtags' => 'none', 'examples' => ['Hello']],
    ]],
    'notifications' => ['/api/v1/me/notification-settings', [
        'problems_email' => false,
        'push' => false,
        'timezone' => 'Asia/Makassar',
    ]],
    'profile and region' => ['/api/v1/me/profile', [
        'theme' => 'dark',
        'week_start' => 7,
        'time_format' => '12h',
        'headline' => 'Social media manager',
        'bio' => 'I plan and post.',
        'location' => 'Remote',
    ]],
    'reports' => ['/api/v1/me/report-settings', [
        'send_day' => 5,
        'send_time' => '14:00',
        'from_name' => 'Studio Rani',
        'business_name' => 'Rani Studio',
    ]],
]);
