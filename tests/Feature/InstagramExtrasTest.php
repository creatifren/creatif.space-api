<?php

use App\Models\Plan;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\User;
use App\Support\Credits;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/* Tags on the picture, co-authors and a place on Instagram (Rizal 26 Dec 2026). */

beforeEach(function () {
    foreach (Plan::all() as $plan) {
        $plan->update(['quotas' => [...$plan->quotas, 'social_posts_monthly' => 0, 'credits_monthly' => 0]]);
    }
    config(['services.social.provider' => 'outstand', 'services.outstand.key' => 'sk_test', 'services.outstand.base_url' => 'https://api.outstand.test/v1']);
    Notification::fake();
    Http::fake(['api.outstand.test/v1/posts*' => Http::response(['success' => true, 'post' => ['id' => 'op_1', 'publishedAt' => null]])]);
    $this->user = User::factory()->create();
    Credits::grant($this->user, 30_000, 'Test');
    $this->ig = SocialAccount::factory()->for($this->user)->create(['platform' => 'instagram', 'provider' => 'outstand', 'provider_account_id' => 'out_ig']);
    $this->photos = [['url' => 'https://cdn.example.test/a.jpg?sig=1'], ['url' => 'https://cdn.example.test/b.jpg?sig=1']];
    $this->send = fn (array $options, array $extra = []) => $this->actingAs($this->user)->postJson('/api/v1/social-posts', [
        'caption' => 'Launch', 'account_ids' => [$this->ig->ulid], 'media' => $this->photos, 'options' => [$this->ig->ulid => $options], ...$extra,
    ]);
});

function igBody(): array
{
    return Http::recorded(fn (HttpRequest $r) => $r->method() !== 'GET')->last()[0]->data()['instagram'] ?? [];
}

it('sends tags, co-authors and the place in the relay’s own names', function () {
    ($this->send)([
        'user_tags' => [['username' => '@Kopi.Senja', 'media_index' => 1, 'x' => 0.25, 'y' => 0.5], ['username' => 'kopi.senja', 'media_index' => 1, 'x' => 0.3, 'y' => 0.5]],
        'collaborators' => ['@Dewi', 'dewi', 'budi'],
        'location_id' => '1234567890',
    ])->assertCreated()->assertJsonPath('data.targets.0.instagram.collaborators', ['dewi', 'budi']);

    expect(igBody())->toBe([
        'userTags' => [['username' => 'kopi.senja', 'x' => 0.25, 'y' => 0.5, 'mediaIndex' => 1]],
        'collaborators' => ['dewi', 'budi'],
        'locationId' => '1234567890',
    ]);
});

it('sends a story its tags only', function () {
    $this->photos = [$this->photos[0]];
    ($this->send)(['user_tags' => [['username' => 'a', 'x' => 0, 'y' => 1]], 'collaborators' => ['b'], 'location_id' => '123'], ['type' => 'story'])->assertCreated();
    expect(igBody())->toEqual(['publishAsStory' => true, 'userTags' => [['username' => 'a', 'x' => 0.0, 'y' => 1.0]]]);
});

it('keeps a tag on its own photo when the photos move, and drops it with the photo', function () {
    ($this->send)(['user_tags' => [['username' => 'a', 'media_index' => 0, 'x' => 0.1, 'y' => 0.1]]], ['scheduled_at' => now()->addDays(2)->toIso8601String()])->assertCreated();
    $post = SocialPost::query()->sole();
    $edit = fn (array $media) => $this->patchJson("/api/v1/social-posts/{$post->ulid}", ['media' => $media])->assertOk();

    $edit([['url' => 'https://cdn.example.test/b.jpg?sig=2'], ['url' => 'https://cdn.example.test/a.jpg?sig=2']]);
    expect(igBody()['userTags'][0]['mediaIndex'])->toBe(1);

    $edit([['url' => 'https://cdn.example.test/b.jpg?sig=3']])->assertJsonPath('data.targets.0.instagram', null);
    expect(igBody())->toBe([]);
});

it('changes and removes them on a draft', function () {
    $id = ($this->send)(['user_tags' => [['username' => 'a', 'x' => 0.1, 'y' => 0.1]], 'collaborators' => ['b']], ['draft' => true])->assertCreated()->json('data.id');
    $patch = fn (array $o) => $this->patchJson("/api/v1/social-posts/{$id}", ['options' => [$this->ig->ulid => $o]])->assertOk();
    $patch(['user_tags' => []])->assertJsonPath('data.targets.0.instagram.user_tags', [])->assertJsonPath('data.targets.0.instagram.collaborators', ['b']);
    $patch(['collaborators' => null, 'location_id' => null])->assertJsonPath('data.targets.0.instagram', null);
});

it('refuses what Instagram would', function (array $options) {
    ($this->send)($options)->assertStatus(422);
    Http::assertNothingSent();
})->with([
    'no spot on a photo' => [['user_tags' => [['username' => 'a']]]],
    'a photo that is not there' => [['user_tags' => [['username' => 'a', 'media_index' => 5, 'x' => 0, 'y' => 0]]]],
    'a name with a space' => [['collaborators' => ['a b']]],
    'four co-authors' => [['collaborators' => ['a', 'b', 'c', 'd']]],
    'a place by name' => [['location_id' => 'Male']],
]);

it('sends nothing new for a post without them', function () {
    ($this->send)([])->assertCreated();
    expect(igBody())->toBe([]);
});

it('refuses two Instagram accounts with different people on one post, and takes the same ones', function () {
    $other = SocialAccount::factory()->for($this->user)->create(['platform' => 'instagram', 'provider' => 'outstand', 'provider_account_id' => 'out_ig2']);
    $two = ['account_ids' => [$this->ig->ulid, $other->ulid]];
    ($this->send)(['collaborators' => ['alice']], $two)->assertStatus(422);
    Http::assertNothingSent();

    $same = ['collaborators' => ['alice'], 'location_id' => '1234567890'];
    ($this->send)([], [...$two, 'options' => [$this->ig->ulid => $same, $other->ulid => array_reverse($same)]])->assertCreated();
    expect(igBody())->toBe(['collaborators' => ['alice'], 'locationId' => '1234567890']);
});

it('shows only what is sent', function () {
    $draft = fn (array $options, array $extra = []) => ($this->send)($options, ['draft' => true, ...$extra])->assertCreated();
    $video = ['url' => 'https://cdn.example.test/v.mp4'];
    $draft(['user_tags' => [['username' => 'a', 'media_index' => 1]]], ['media' => [$this->photos[0], $video]])->assertJsonPath('data.targets.0.instagram', null);
    $draft(['user_tags' => [['username' => 'a']]], ['media' => [$video]])->assertJsonPath('data.targets.0.instagram.user_tags.0.username', 'a');
    $draft(['collaborators' => ['b'], 'location_id' => '123'], ['type' => 'story', 'media' => [$this->photos[0]]])->assertJsonPath('data.targets.0.instagram', null);

    $fb = SocialAccount::factory()->for($this->user)->create(['platform' => 'facebook', 'provider' => 'outstand', 'provider_account_id' => 'out_fb']);
    $draft([], ['account_ids' => [$fb->ulid], 'options' => [$fb->ulid => ['collaborators' => ['b']]]])->assertJsonPath('data.targets.0.instagram', null);
});

it('keeps the old tags when the rest of the edit is refused', function () {
    $id = ($this->send)(['collaborators' => ['b']], ['draft' => true])->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/social-posts/{$id}", ['options' => [$this->ig->ulid => ['collaborators' => ['c']]], 'account_ids' => ['nobody']])->assertStatus(422);
    $this->getJson("/api/v1/social-posts/{$id}")->assertJsonPath('data.targets.0.instagram.collaborators', ['b']);
});

it('compares what the accounts would send, not what is stored', function () {
    $other = SocialAccount::factory()->for($this->user)->create(['platform' => 'instagram', 'provider' => 'outstand', 'provider_account_id' => 'out_ig2']);
    $ids = ['account_ids' => [$this->ig->ulid, $other->ulid]];
    ($this->send)([], [...$ids, 'options' => [$this->ig->ulid => ['collaborators' => ['a', 'b']], $other->ulid => ['collaborators' => ['b', 'a']]]])->assertCreated();
    // The fake relay gives every post the same id.
    SocialPost::query()->forceDelete();
    ($this->send)(['collaborators' => ['a']], [...$ids, 'type' => 'story', 'media' => [$this->photos[0]]])->assertCreated();
    SocialPost::query()->forceDelete();

    // The tagged photo is gone: neither account has anything to send.
    $id = ($this->send)(['user_tags' => [['username' => 'a', 'x' => 0.1, 'y' => 0.1]]], [...$ids, 'draft' => true])->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/social-posts/{$id}", ['media' => [$this->photos[1]]])->assertOk();
    $this->postJson("/api/v1/social-posts/{$id}/send")->assertOk();
});

it('says so before the client is asked, not after their yes', function () {
    $other = SocialAccount::factory()->for($this->user)->create(['platform' => 'instagram', 'provider' => 'outstand', 'provider_account_id' => 'out_ig2']);
    $id = ($this->send)(['collaborators' => ['a']], ['account_ids' => [$this->ig->ulid, $other->ulid], 'draft' => true])->assertCreated()->json('data.id');
    $this->postJson("/api/v1/social-posts/{$id}/send", ['approval' => 'client', 'scheduled_at' => now()->addDays(3)->toIso8601String()])->assertStatus(422);
    $this->postJson("/api/v1/social-posts/{$id}/send", ['approval' => 'awaiting'])->assertStatus(422);
    SocialPost::query()->where('ulid', $id)->update(['scheduled_at' => now()->addDays(3)]);
    $this->postJson('/api/v1/social-approval-links', ['post_ids' => [$id], 'approver_email' => 'client@example.test'])->assertStatus(422)->assertJsonPath('code', 'publish_preflight_failed');
    expect(SocialPost::query()->where('ulid', $id)->sole()->status->value)->toBe('draft');
});
