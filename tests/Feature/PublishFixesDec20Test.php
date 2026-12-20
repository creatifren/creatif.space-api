<?php

use App\Jobs\FailUnconfirmedPublishes;
use App\Services\OutstandService;
use App\Support\PublishFailure;

/*
 * 20 Dec 2026 (CS_CEO_5): every PNG photo post to TikTok failed with
 * file_format_check_failed, media-download timeouts were shown as "caption
 * too long", and pending destinations older than a day were never settled.
 */

it('turns PNG bytes into a JPEG with transparency on white', function () {
    if (! function_exists('imagecreatetruecolor')) {
        $this->markTestSkipped('GD is not installed');
    }
    $img = imagecreatetruecolor(4, 3);
    imagesavealpha($img, true);
    imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
    ob_start();
    imagepng($img);
    $png = (string) ob_get_clean();

    $jpeg = OutstandService::jpegFromPngBytes($png);

    expect($jpeg)->not->toBeNull();
    $info = getimagesizefromstring((string) $jpeg);
    expect($info['mime'])->toBe('image/jpeg')
        ->and($info[0])->toBe(4)
        ->and($info[1])->toBe(3);
    $out = imagecreatefromstring((string) $jpeg);
    $rgb = imagecolorsforindex($out, imagecolorat($out, 1, 1));
    expect($rgb['red'])->toBeGreaterThan(240)->and($rgb['green'])->toBeGreaterThan(240);
});

it('returns null for bytes that are not an image', function () {
    expect(OutstandService::jpegFromPngBytes('not an image'))->toBeNull();
});

it('classifies a media download timeout as unreachable media, not a long caption', function () {
    $threads = PublishFailure::classify('Threads API error (400) while creating container: An unknown error occurred - Timeout - It takes too long to download the media.', 'threads');
    $instagram = PublishFailure::classify('Failed to create Instagram media container: 400 - {"error":{"message":"Timeout","code":-2,"error_subcode":2207003}}', 'instagram');

    expect($threads['reason_code'])->toBe('media_unreachable')
        ->and($instagram['reason_code'])->toBe('media_unreachable');
});

it('classifies a TikTok file format refusal as a media problem', function () {
    $r = PublishFailure::classify('TikTok publish failed: file_format_check_failed', 'tiktok');

    expect($r['reason_code'])->toBe('media_spec');
});

it('keeps a real long caption as content_too_long', function () {
    expect(PublishFailure::classify('The caption is too long: exceeds the maximum length', 'x')['reason_code'])->toBe('content_too_long');
});

it('runs the daily sweep with a 90-day window', function () {
    expect((new FailUnconfirmedPublishes)->lookbackHours)->toBe(24)
        ->and((new FailUnconfirmedPublishes(FailUnconfirmedPublishes::WIDE_LOOKBACK_HOURS))->lookbackHours)->toBe(2160);
});
