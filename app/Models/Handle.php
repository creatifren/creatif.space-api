<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HandleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int|null $user_id
 * @property string $name
 * @property bool $is_reserved
 * @property int|null $previous_user_id
 * @property CarbonImmutable|null $released_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User|null $user
 */
class Handle extends Model
{
    /** @use HasFactory<HandleFactory> */
    use HasFactory;

    /**
     * Handles a creator may never claim, seeded and kept in sync with the
     * frontend's route names (see ReservedHandleSeeder).
     */
    protected $fillable = [
        'user_id',
        'name',
        'is_reserved',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_reserved' => 'boolean',
            'released_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Days a username must be held before it can be changed again. Counted
     * from `updated_at`, which both a fresh claim and an in-place reassign
     * set; nothing else writes a user's handle row.
     */
    public const CHANGE_COOLDOWN_DAYS = 7;

    /**
     * When the owner may next change away from this handle.
     */
    public function changeableAt(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->updated_at)->addDays(self::CHANGE_COOLDOWN_DAYS);
    }

    /**
     * Normalise raw input into handle shape: lowercase, a-z 0-9 hyphen, max 30.
     */
    public static function normalize(string $raw): string
    {
        return substr(preg_replace('/[^a-z0-9-]/', '', strtolower($raw)) ?? '', 0, 30);
    }

    /**
     * Pages of the app and the site at creatif.space/{name}, here and not only
     * in ReservedHandleSeeder: a deploy does not run seeders, and a handle with
     * such a name has its profile and its clients' links hidden by the page.
     * Add a new top-level page of either site here.
     */
    public const ROUTES = [
        // App (creatif.space src/app)
        'approvals', 'brand', 'channels', 'compose', 'connect', 'engage', 'example', 'icons', 'insight', 'media', 'more', 'oauth',
        'preferences', 'reports', 'shared-plans', 'social', 'space', 'whats-new',
        // Site (creatifspace)
        'alternatives', 'contact-sales', 'delete-account', 'docs', 'learn', 'mcp',
        'publish', 'refund', 'roadmap', 'schedule', 'templates',
    ];

    /**
     * A handle is available when it does not exist, or exists released and
     * out of its 30-day grace window (still owned by no one, not reserved).
     */
    public static function isAvailable(string $name): bool
    {
        if (in_array($name, self::ROUTES, true)) {
            return false;
        }

        $existing = static::query()->where('name', $name)->first();

        if ($existing === null) {
            return true;
        }

        return ! $existing->is_reserved
            && $existing->user_id === null
            && $existing->released_at !== null
            && $existing->released_at->addDays(30)->isPast();
    }
}
