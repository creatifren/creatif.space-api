<?php

namespace App\Support\Media;

use App\Models\File;
use App\Models\User;
use GdImage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * One picture, all sizes (Rizal 26 Dec 2026): the crops a feed post, a story
 * and a Pin want, cut around the spot that has to stay in view. Each is a new
 * library file; the original is never touched. Never upscaled.
 */
final class PictureSizes
{
    /** name => [width, height, what the file is called] */
    public const SIZES = [
        'feed' => [1080, 1350, 'feed'],
        'story' => [1080, 1920, 'story'],
        'pin' => [1000, 1500, 'pin'],
    ];

    private const QUALITY = 90;

    /**
     * @param  list<string>  $sizes
     * @param  float  $x  0 to 100: the spot to keep, from the left
     * @param  float  $y  0 to 100: from the top
     * @return array<string, File>
     */
    public static function make(User $owner, File $file, array $sizes, float $x, float $y): array
    {
        $image = self::open($file);
        $flat = [];
        foreach ($sizes as $size) {
            $flat[$size] = self::cut($image, self::SIZES[$size][0], self::SIZES[$size][1], $x, $y);
        }
        MediaQuota::assertUploadFits($owner, (int) array_sum(array_map(fn (array $f): int => strlen($f['bytes']), $flat)));

        $disk = Storage::disk($file->disk);
        $made = [];
        $stored = [];
        try {
            foreach ($flat as $size => $f) {
                $ulid = (string) str()->ulid();
                $name = mb_substr(pathinfo($file->name, PATHINFO_FILENAME), 0, 180).' '.self::SIZES[$size][2].'.jpg';
                $path = File::keyFor($owner, $ulid, $name, 'image/jpeg');
                // The disk says no with false, not with an exception.
                if ($disk->put($path, $f['bytes'], ['ContentType' => 'image/jpeg']) !== true) {
                    throw new RuntimeException('The cut picture could not be stored.');
                }
                $stored[] = $path;
                $made[$size] = File::create([
                    'user_id' => $owner->id, 'folder_id' => $file->folder_id, 'ulid' => $ulid, 'disk' => $file->disk, 'path' => $path,
                    'name' => $name, 'mime_type' => 'image/jpeg', 'size_bytes' => strlen($f['bytes']), 'checksum' => md5($f['bytes']),
                    'width' => $f['w'], 'height' => $f['h'], 'status' => File::STATUS_READY, 'source' => 'upload',
                ]);
            }
        } catch (Throwable $e) {
            foreach ($made as $done) {
                $done->forceDelete();
            }
            $disk->delete($stored);

            throw $e;
        }

        return $made;
    }

    private static function open(File $file): GdImage
    {
        $bytes = str_starts_with($file->mime_type, 'image/') ? Storage::disk($file->disk)->get($file->path) : null;
        // The picture's own size: what the browser said at upload may be wrong or missing.
        $size = is_string($bytes) && $bytes !== '' ? @getimagesizefromstring($bytes) : false;
        if ($size === false) {
            throw self::cannot();
        }
        if ($size[0] * $size[1] > MediaVariants::MAX_PIXELS) {
            throw ValidationException::withMessages(['file' => 'This picture is too large to cut here. Use one under 50 megapixels.']);
        }
        // As GenerateMediaVariants: a 50 megapixel photo, turned upright, needs about 400 MB.
        @ini_set('memory_limit', '512M');
        $image = is_string($bytes) && $bytes !== '' ? @imagecreatefromstring($bytes) : false;
        if (! $image instanceof GdImage) {
            throw self::cannot();
        }

        return MediaVariants::orient($image, ExifOrientation::fromJpeg((string) $bytes));
    }

    private static function cannot(): ValidationException
    {
        return ValidationException::withMessages(['file' => 'This file cannot be cut into sizes. Use a JPG, PNG or WebP photo.']);
    }

    /** @return array{bytes: string, w: int, h: int} */
    private static function cut(GdImage $image, int $width, int $height, float $x, float $y): array
    {
        [$w, $h] = [imagesx($image), imagesy($image)];
        // The largest frame of this shape that fits, moved towards the spot.
        $scale = min($w / $width, $h / $height);
        [$cw, $ch] = [max(1, (int) floor($width * $scale)), max(1, (int) floor($height * $scale))];
        $left = (int) round(min(max($w * $x / 100 - $cw / 2, 0), $w - $cw));
        $top = (int) round(min(max($h * $y / 100 - $ch / 2, 0), $h - $ch));
        [$tw, $th] = $scale >= 1 ? [$width, $height] : [$cw, $ch];

        // JPEG has no alpha: transparent areas land on white.
        $canvas = imagecreatetruecolor(max(1, $tw), max(1, $th));
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, $left, $top, $tw, $th, $cw, $ch);
        ob_start();
        imagejpeg($canvas, null, self::QUALITY);

        return ['bytes' => (string) ob_get_clean(), 'w' => $tw, 'h' => $th];
    }
}
