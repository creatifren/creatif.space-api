<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * v1.32 Version history: what the client was shown each time — sent for
 * approval, sent again after changes, or edited after approval and kept
 * approved ("Edited after approval", shown to the client in "What changed").
 *
 * @property int $id
 * @property int $social_post_id
 * @property int $version
 * @property string $kind sent | resent | edited_kept
 * @property string|null $caption
 * @property list<array<string, mixed>>|null $media
 * @property array<string, string>|null $captions_by_channel
 * @property int|null $created_by
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class SocialPostVersion extends Model
{
    public const UPDATED_AT = null;

    public const KINDS = ['sent', 'resent', 'edited_kept'];

    protected $fillable = ['social_post_id', 'version', 'kind', 'caption', 'media', 'captions_by_channel', 'created_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['media' => 'array', 'captions_by_channel' => 'array', 'version' => 'integer'];
    }

    /** @return BelongsTo<SocialPost, $this> */
    public function post(): BelongsTo
    {
        return $this->belongsTo(SocialPost::class, 'social_post_id');
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
