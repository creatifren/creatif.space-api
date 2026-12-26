<?php

use App\Models\SocialAccount;
use App\Models\SocialApprovalLink;
use App\Models\SocialPost;
use App\Models\SocialPostComment;
use App\Models\User;
use Illuminate\Support\Facades\Notification;

/* A client points at the picture when asking for a change (Rizal 26 Dec 2026). */

beforeEach(function () {
    Notification::fake();
    $this->owner = User::factory()->create();
    $this->client = User::factory()->create(['email' => 'dewi@kopi.test', 'name' => 'Dewi', 'email_verified_at' => now()]);
    $this->post = SocialPost::factory()->for($this->owner)->create([
        'provider_post_id' => null, 'status' => 'scheduled', 'approval' => 'client', 'scheduled_at' => now()->addDays(4),
        'media' => [['url' => 'https://assets.creatif.test/a.jpg'], ['url' => 'https://assets.creatif.test/b.jpg']],
    ]);
    $this->post->targets()->create(['social_account_id' => SocialAccount::factory()->for($this->owner)->create()->id, 'status' => 'pending']);
    $link = SocialApprovalLink::create(['user_id' => $this->owner->id, 'title' => 'Plan', 'approver_email' => 'dewi@kopi.test', 'approver_bound_at' => now()]);
    $link->posts()->attach($this->post->id);
    $this->url = "/api/v1/a/{$link->token}/posts/{$this->post->ulid}/decision";
});

function ask(array $input)
{
    return test()->actingAs(test()->client)->postJson(test()->url, ['decision' => 'revise', ...$input]);
}

it('keeps the points with the words, numbered, and says when a picture was replaced', function () {
    $points = [['slide' => 1, 'x' => 12.345, 'y' => 80, 'text' => ' Logo  bigger '], ['slide' => 0, 'x' => 0, 'y' => 100, 'text' => 'Crop this']];
    $c = ask(['reason' => 'Two things', 'points' => $points])->assertOk()->json('data.comments.0');
    expect($c['body'])->toBe("Two things\n1. Logo bigger (photo 2)\n2. Crop this (photo 1)")
        ->and($c['points'])->toEqual([
            ['slide' => 1, 'x' => 12.35, 'y' => 80, 'text' => 'Logo bigger', 'current' => true],
            ['slide' => 0, 'x' => 0, 'y' => 100, 'text' => 'Crop this', 'current' => true],
        ]);
    // The same request again (a beacon after the fetch) is recorded once.
    ask(['reason' => 'Two things', 'points' => $points])->assertOk();
    expect(SocialPostComment::query()->count())->toBe(1);

    // Same words, moved: that is a new request.
    ask(['reason' => 'Two things', 'points' => [['slide' => 1, 'x' => 50, 'y' => 80, 'text' => 'Logo bigger'], $points[1]]])->assertOk();
    expect(SocialPostComment::query()->count())->toBe(2)->and(SocialPostComment::query()->latest('id')->first()->points[0]['x'])->toEqual(50);
    SocialPostComment::query()->latest('id')->first()->delete();

    // The owner replaces photo 2: its number is no longer drawn, the words stay.
    $this->post->fresh()->update(['media' => [['url' => 'https://assets.creatif.test/a.jpg?sig=new'], ['url' => 'https://assets.creatif.test/c.jpg']]]);
    $owner = $this->actingAs($this->owner)->getJson("/api/v1/social-posts/{$this->post->ulid}/comments")->assertOk()->json('data.0.points');
    expect(array_column($owner, 'current'))->toBe([false, true]);
});

it('needs words or a point, and takes points only with a change request', function () {
    ask([])->assertStatus(422)->assertJsonValidationErrors('reason');
    ask(['points' => []])->assertStatus(422);
    ask(['points' => [['slide' => 0, 'x' => 5, 'y' => 5, 'text' => '   ']]])->assertStatus(422);
    ask(['points' => [['slide' => 0, 'x' => 101, 'y' => 5, 'text' => 'Here']]])->assertStatus(422);
    ask(['points' => array_fill(0, 11, ['slide' => 0, 'x' => 5, 'y' => 5, 'text' => 'Here'])])->assertStatus(422);
    ask(['decision' => 'approve', 'points' => [['slide' => 0, 'x' => 5, 'y' => 5, 'text' => 'Here']]])->assertStatus(422);
    expect($this->post->fresh()->approval->value)->toBe('client');

    ask(['points' => [['slide' => 0, 'x' => 5, 'y' => 5, 'text' => 'Here']]])->assertOk()->assertJsonPath('data.comments.0.body', '1. Here (photo 1)');
});

it('answers a plain request as before', function () {
    ask(['reason' => 'Softer words'])->assertOk()->assertJsonPath('data.comments.0.body', 'Softer words')->assertJsonPath('data.comments.0.points', []);
});
