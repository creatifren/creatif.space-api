<?php

use App\Jobs\RefreshTikTokPngMedia;
use App\Models\File;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\User;
use App\Services\Analytics;
use App\Services\OutstandService;
use App\Support\SocialPostRelay;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/*
 * 23 Dec 2026: posts given to Outstand before the PNG → JPEG fix (20 Dec)
 * kept their PNGs there and failed on TikTok at their time (20 and 22 Dec).
 */

beforeEach(function () {
    if (! function_exists('imagecreatetruecolor')) {
        $this->markTestSkipped('GD is not installed');
    }
    Carbon::setTestNow(Carbon::parse('2026-12-23 08:00:00', 'UTC'));
    config([
        'services.social.provider' => 'outstand',
        'services.outstand.key' => 'sk_test',
        'services.outstand.base_url' => 'https://api.outstand.test/v1',
    ]);
    Cache::flush();
    Analytics::fake();
    Storage::fake('s3');
    rtpRelay();
});

function rtpRelay(int $patchStatus = 200): void
{
    Http::swap(new Factory);
    Http::fake([
        'api.outstand.test/v1/media/upload' => Http::response(['success' => true, 'data' => ['id' => 'm1', 'upload_url' => 'https://outstand-media.r2.test/put/m1', 'expires_in' => 3600]]),
        'outstand-media.r2.test/*' => Http::response('', 200),
        'api.outstand.test/v1/media/m1/confirm' => Http::response(['success' => true, 'data' => ['id' => 'm1', 'url' => 'https://media.outstand.so/org_x/m1/photo.jpg']]),
        'api.outstand.test/v1/posts/*' => Http::response(['success' => $patchStatus === 200], $patchStatus),
    ]);
}

/** A scheduled post already at Outstand, with one library photo. */
function rtpPost(string $platform = 'tiktok', string $mime = 'image/png', array $with = []): SocialPost
{
    static $n = 100;
    $n++;
    $user = User::factory()->create();
    $ulid = '01M7AZ2QDP4WHM21D0Z0675'.$n;
    $path = "u/{$user->ulid}/{$ulid}.".($mime === 'image/png' ? 'png' : 'jpg');
    File::factory()->for($user)->create(['ulid' => $ulid, 'path' => $path, 'mime_type' => $mime]);
    $img = imagecreatetruecolor(4, 5);
    ob_start();
    $mime === 'image/png' ? imagepng($img) : imagejpeg($img);
    Storage::disk('s3')->put($path, (string) ob_get_clean());

    $post = SocialPost::factory()->for($user)->create([
        'provider' => 'outstand', 'provider_post_id' => 'op_'.$n, 'status' => 'scheduled',
        'caption' => 'See you in 2027', 'scheduled_at' => Carbon::parse('2026-12-30 11:00:00', 'UTC'),
        'media' => [['url' => "https://acct.r2.cloudflarestorage.com/creatif-space/{$path}?X-Amz-Signature=x"]],
        ...$with,
    ]);
    $post->forceFill(['created_at' => $with['created_at'] ?? Carbon::parse('2026-11-29 02:00:00', 'UTC')])->saveQuietly();
    foreach (array_unique([$platform, 'linkedin']) as $p) {
        $account = SocialAccount::factory()->for($user)->create(['platform' => $p, 'provider' => 'outstand']);
        $post->targets()->create(['social_account_id' => $account->id, 'status' => 'pending']);
    }

    return $post;
}

function rtpRun(): void
{
    (new RefreshTikTokPngMedia)->handle(app(SocialPostRelay::class), app(OutstandService::class));
}

function rtpPatches(): int
{
    return Http::recorded(fn (HttpRequest $r) => $r->method() === 'PATCH')->count();
}

it('sends the media again as JPEG, keeps caption and slot, and does it once', function () {
    $post = rtpPost();
    $before = $post->fresh()->getAttributes();

    rtpRun();
    rtpRun();

    expect(rtpPatches())->toBe(1);
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/media/upload')
        && $r['content_type'] === 'image/jpeg' && str_ends_with($r['filename'], '.jpg'));
    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PUT' && str_starts_with($r->body(), "\xFF\xD8\xFF"));
    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PATCH'
        && $r->url() === 'https://api.outstand.test/v1/posts/'.$post->provider_post_id
        && $r['scheduledAt'] === '2026-12-30T11:00:00Z'
        && $r['containers'][0]['content'] === 'See you in 2027'
        && $r['containers'][0]['media'][0]['url'] === 'https://media.outstand.so/org_x/m1/photo.jpg'
        && str_ends_with($r['containers'][0]['media'][0]['filename'], '.jpg')
        && $r['tiktok']['postMode'] === 'DIRECT_POST');
    // Our row is untouched: same slot, status, caption, media.
    expect($post->fresh()->getAttributes())->toBe($before);
});

it('counts the slot in UTC: a post two hours away is still sent again', function () {
    rtpPost(with: ['scheduled_at' => Carbon::parse('2026-12-23 10:00:00', 'UTC')]);

    rtpRun();

    expect(rtpPatches())->toBe(1);
});

it('keeps each network\'s own caption and placement', function () {
    $post = rtpPost(with: ['type' => 'reels']);
    $facebook = SocialAccount::factory()->for($post->user)->create(['platform' => 'facebook', 'provider' => 'outstand']);
    $post->targets()->create(['social_account_id' => $facebook->id, 'status' => 'pending', 'configuration' => ['caption' => 'For Facebook']]);

    rtpRun();

    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'PATCH'
        && $r['facebook']['content'] === 'For Facebook' && $r['facebook']['publishAsReel'] === true
        && ! array_key_exists('accounts', $r->data()));
});

it('leaves a post alone when one of its files was deleted', function () {
    $post = rtpPost();
    $gone = '01M7AZ2QDP4WHM21D0Z0675999';
    $post->update(['media' => [...$post->media, ['url' => "https://acct.r2.cloudflarestorage.com/creatif-space/u/{$post->user->ulid}/{$gone}.jpg?X-Amz-Signature=x"]]]);

    rtpRun();

    Http::assertNothingSent();
});

it('does not touch the relay when a PNG cannot be converted', function () {
    $post = rtpPost();
    Storage::disk('s3')->put(File::query()->where('user_id', $post->user_id)->firstOrFail()->path, 'not an image');

    rtpRun();

    expect(rtpPatches())->toBe(0);
});

it('sends the newest version when the post is moved while the update is on its way', function () {
    $post = rtpPost();
    $moved = false;
    Http::swap(new Factory);
    Http::fake([
        'api.outstand.test/v1/media/upload' => Http::response(['success' => true, 'data' => ['id' => 'm1', 'upload_url' => 'https://outstand-media.r2.test/put/m1']]),
        'outstand-media.r2.test/*' => Http::response('', 200),
        'api.outstand.test/v1/media/m1/confirm' => Http::response(['success' => true, 'data' => ['id' => 'm1', 'url' => 'https://media.outstand.so/org_x/m1/photo.jpg']]),
        'api.outstand.test/v1/posts/*' => function () use ($post, &$moved) {
            if (! $moved) {
                $moved = true;
                SocialPost::query()->findOrFail($post->id)->update(['scheduled_at' => Carbon::parse('2027-01-02 11:00:00', 'UTC')]);
            }

            return Http::response(['success' => true]);
        },
    ]);

    rtpRun();

    $slots = Http::recorded(fn (HttpRequest $r) => $r->method() === 'PATCH')->map(fn ($pair) => $pair[0]['scheduledAt'])->values()->all();
    expect($slots)->toBe(['2026-12-30T11:00:00Z', '2027-01-02T11:00:00Z']);
});

it('leaves every other post alone', function (string $platform, string $mime, array $with) {
    rtpPost($platform, $mime, $with);

    rtpRun();

    Http::assertNothingSent();
})->with([
    'a JPEG photo' => ['tiktok', 'image/jpeg', []],
    'no TikTok on it' => ['instagram', 'image/png', []],
    'not at the relay yet' => ['tiktok', 'image/png', ['provider_post_id' => null]],
    'cancelled' => ['tiktok', 'image/png', ['status' => 'cancelled']],
    'about to go out' => ['tiktok', 'image/png', ['scheduled_at' => '2026-12-23 08:10:00']],
    'made after the fix' => ['tiktok', 'image/png', ['created_at' => '2026-12-21 09:00:00']],
]);

it('tries again on the next run when the relay is down', function () {
    rtpPost();
    rtpRelay(500);
    rtpRun();

    rtpRelay();
    rtpRun();

    expect(rtpPatches())->toBe(1);
});
