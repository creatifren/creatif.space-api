<?php

use App\Models\File;
use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/* One picture, all sizes (Rizal 26 Dec 2026). */

beforeEach(function () {
    Storage::fake('s3');
    Queue::fake();
    $this->user = User::factory()->create();
    // Left half red, right half blue.
    $this->photo = function (int $w, int $h): File {
        $image = imagecreatetruecolor($w, $h);
        imagefilledrectangle($image, 0, 0, intdiv($w, 2) - 1, $h, (int) imagecolorallocate($image, 255, 0, 0));
        imagefilledrectangle($image, intdiv($w, 2), 0, $w, $h, (int) imagecolorallocate($image, 0, 0, 255));
        ob_start();
        imagepng($image);
        $bytes = (string) ob_get_clean();
        $file = File::factory()->for($this->user)->create(['name' => 'Kopi.png', 'mime_type' => 'image/png', 'width' => $w, 'height' => $h, 'size_bytes' => strlen($bytes), 'status' => File::STATUS_READY]);
        Storage::disk($file->disk)->put($file->path, $bytes);

        return $file;
    };
    $this->ask = fn (File $f, array $in) => $this->actingAs($this->user)->postJson("/api/v1/files/{$f->ulid}/sizes", $in);
});

it('cuts each size around the spot, as new files', function () {
    $file = ($this->photo)(3000, 3000);
    ($this->ask)($file, ['sizes' => ['feed', 'story', 'pin'], 'x' => 10, 'y' => 50])->assertCreated()
        ->assertJsonPath('data.feed.width', 1080)->assertJsonPath('data.feed.height', 1350)
        ->assertJsonPath('data.story.height', 1920)->assertJsonPath('data.pin.height', 1500);

    $story = File::query()->where('name', 'Kopi story.jpg')->sole();
    $cut = imagecreatefromstring((string) Storage::disk($story->disk)->get($story->path));
    $left = imagecolorsforindex($cut, imagecolorat($cut, 800, 900));
    expect($left['red'])->toBeGreaterThan(200)->and($left['blue'])->toBeLessThan(60)
        ->and($story->size_bytes)->toBe(strlen((string) Storage::disk($story->disk)->get($story->path)))
        ->and($file->fresh()->width)->toBe(3000);
});

it('never makes a small picture bigger', function () {
    ($this->ask)(($this->photo)(400, 500), ['sizes' => ['feed']])->assertCreated()->assertJsonPath('data.feed.width', 400)->assertJsonPath('data.feed.height', 500);
});

it('refuses somebody else’s file, a video, and an unknown size', function () {
    $file = ($this->photo)(400, 500);
    $this->actingAs(User::factory()->create())->postJson("/api/v1/files/{$file->ulid}/sizes", ['sizes' => ['feed']])->assertNotFound();
    ($this->ask)($file, ['sizes' => ['banner']])->assertStatus(422);
    $file->update(['mime_type' => 'video/mp4']);
    ($this->ask)($file, ['sizes' => ['feed']])->assertStatus(422);
    expect(File::query()->count())->toBe(1);
});

it('says so when a size could not be stored, and leaves nothing behind', function () {
    $file = ($this->photo)(400, 500);
    $bytes = Storage::disk($file->disk)->get($file->path);
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('get')->andReturn($bytes);
    $disk->shouldReceive('put')->twice()->andReturn(true, false);
    $disk->shouldReceive('delete')->once()->withArgs(fn (array $paths) => count($paths) === 1);
    Storage::set($file->disk, $disk);

    ($this->ask)($file, ['sizes' => ['feed', 'story']])->assertStatus(500);
    expect(File::query()->count())->toBe(1);
});

it('reads the picture’s real size, not the one told at upload', function () {
    $file = ($this->photo)(100, 100);
    // Only the header says 8000 × 6300: nothing that large is ever drawn here.
    $png = (string) Storage::disk($file->disk)->get($file->path);
    $head = 'IHDR'.pack('N2', 8000, 6300).substr($png, 24, 5);
    Storage::disk($file->disk)->put($file->path, substr($png, 0, 12).$head.pack('N', crc32($head)).substr($png, 33));
    ($this->ask)($file, ['sizes' => ['feed']])->assertStatus(422)->assertJsonValidationErrors(['file' => 'under 50 megapixels']);
});
