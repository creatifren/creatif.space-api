<?php

use App\Http\Controllers\Api\V1\InsightTopPostsController;

it('skips video files and gives the first still image as the top post thumbnail', function () {
    expect(InsightTopPostsController::still([
        'https://cdn.example.test/reel/clip.mp4?sig=1',
        null,
        'https://cdn.example.test/p/photo.jpg?sig=2',
    ]))->toBe('https://cdn.example.test/p/photo.jpg?sig=2')
        ->and(InsightTopPostsController::still(['https://cdn.example.test/v/a.MOV']))->toBeNull()
        ->and(InsightTopPostsController::still([]))->toBeNull()
        ->and(InsightTopPostsController::still(['https://scontent.example/v/t51/123_n.webp']))->toBe('https://scontent.example/v/t51/123_n.webp');
});
