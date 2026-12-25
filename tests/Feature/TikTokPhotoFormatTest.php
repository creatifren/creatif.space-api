<?php

use App\Http\Controllers\Api\V1\PublicApprovalController;
use App\Models\File;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Credits;
use App\Support\PublishFailure;
use App\Support\PublishPreflight;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * 25 Dec 2026: TikTok takes JPG and WebP photos only. Library PNGs go out as
 * JPG copies (20 Dec); what cannot be turned into one is named before
 * anything is sent, and a refusal after sending names the format in words.
 */

function tpfProblems(string $platform, array $urls): array
{
    $account = SocialAccount::factory()->create(['platform' => $platform]);

    return PublishPreflight::problems([$account], 'Hi', [], array_map(fn ($u) => ['url' => $u], $urls));
}

function tpfFile(string $mime, string $ext, int $w = 1080, int $h = 1350, ?User $user = null): File
{
    $user ??= User::factory()->create();
    $ulid = (string) Str::ulid();

    return File::factory()->for($user)->create([
        'ulid' => $ulid, 'mime_type' => $mime, 'name' => "photo.{$ext}", 'path' => "u/{$user->ulid}/{$ulid}.{$ext}", 'width' => $w, 'height' => $h,
    ]);
}

it('lets a library PNG, a JPG and a WebP go to TikTok', function () {
    $urls = [tpfFile('image/png', 'png')->url(), tpfFile('image/jpeg', 'jpg')->url(), tpfFile('image/webp', 'webp')->url()];

    expect(tpfProblems('tiktok', $urls))->toBe([]);
});

it('stops a GIF before it is sent to TikTok, and says which image', function () {
    $problems = tpfProblems('tiktok', [tpfFile('image/jpeg', 'jpg')->url(), tpfFile('image/gif', 'gif')->url()]);

    expect($problems)->toHaveCount(1)
        ->and($problems[0]['code'])->toBe('media_spec')
        ->and($problems[0]['reason'])->toBe('TikTok takes JPG or WebP photos only. Image 2 is a GIF. Save it as JPG and add it again, or post to TikTok separately.');
});

it('stops a PNG we cannot turn into a JPG: from outside the library, or too large', function () {
    $outside = tpfProblems('tiktok', ['https://example.com/a.png']);
    $huge = tpfProblems('tiktok', [tpfFile('image/png', 'png', 10000, 8000)->url()]);

    expect($outside[0]['reason'] ?? null)->toContain('Image 1 is a PNG. Save it as JPG')
        ->and($huge[0]['reason'] ?? null)->toContain('Image 1 is a PNG too large for us to turn into a JPG');
});

it('leaves other networks and videos alone', function () {
    expect(tpfProblems('facebook', ['https://example.com/a.png', 'https://example.com/b.gif']))->toBe([])
        ->and(tpfProblems('tiktok', ['https://example.com/a.mp4']))->toBe([])
        ->and(tpfProblems('tiktok', ['https://example.com/no-extension']))->toBe([]);
});

it('names PNG when TikTok refuses the format, without the raw code', function () {
    $r = PublishFailure::classify('TikTok publish failed: file_format_check_failed', 'tiktok');

    expect($r['reason_code'])->toBe('media_spec')
        ->and($r['reason'])->toContain('JPG or WebP photos (not PNG or GIF)')
        ->and($r['reason'])->toContain('send it again')
        ->and($r['reason'])->not->toContain('file_format_check_failed')
        ->and(PublishFailure::shownDetail('media_spec', 'TikTok publish failed: file_format_check_failed'))->toBeNull()
        ->and(PublicApprovalController::refusedBy(new SocialPost, new RuntimeException('file_format_check_failed')))->toContain('JPG or WebP photos');
});

it('sends a new TikTok post with a PNG as a JPG, and refuses a GIF without charging', function () {
    if (! function_exists('imagecreatetruecolor')) {
        $this->markTestSkipped('GD is not installed');
    }
    config(['services.social.provider' => 'outstand', 'services.outstand.key' => 'sk_test', 'services.outstand.base_url' => 'https://api.outstand.test/v1']);
    Http::fake([
        'api.outstand.test/v1/media/upload' => Http::response(['success' => true, 'data' => ['id' => 'm1', 'upload_url' => 'https://outstand-media.test/put/m1']]),
        'outstand-media.test/*' => Http::response('', 200),
        'api.outstand.test/v1/media/m1/confirm' => Http::response(['success' => true, 'data' => ['id' => 'm1', 'url' => 'https://media.outstand.so/org/m1/photo']]),
        'api.outstand.test/*' => Http::response(['success' => true, 'post' => ['id' => 'v1', 'publishedAt' => null]]),
    ]);
    $user = User::factory()->create();
    Subscription::factory()->for($user)->create();
    Credits::grant($user, 30_000, 'Test');
    $tiktok = SocialAccount::factory()->for($user)->create(['platform' => 'tiktok', 'provider' => 'outstand']);
    $png = tpfFile('image/png', 'png', user: $user);
    $gif = tpfFile('image/gif', 'gif', user: $user);

    $img = imagecreatetruecolor(4, 5);
    ob_start();
    imagepng($img);
    Storage::fake('s3');
    Storage::disk('s3')->put($png->path, (string) ob_get_clean());
    Storage::disk('s3')->buildTemporaryUrlsUsing(fn (string $path) => 'https://bucket.example.r2.cloudflarestorage.com/'.$path.'?X-Amz-Signature=abc');

    $send = fn (File $f) => $this->actingAs($user)->postJson('/api/v1/social-posts', [
        'caption' => 'Photo day', 'account_ids' => [$tiktok->ulid], 'file_ids' => [$f->ulid], 'scheduled_at' => now()->addDay()->toIso8601String(),
    ]);

    $send($gif)->assertStatus(422)->assertJsonPath('problems.0.code', 'media_spec');
    Http::assertNothingSent();

    $send($png)->assertCreated();
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/media/upload') && $r['content_type'] === 'image/jpeg');
    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/posts') && str_ends_with($r['containers'][0]['media'][0]['filename'], '.jpg'));
});
