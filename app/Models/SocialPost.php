<?php

namespace App\Models;

use App\Casts\UtcDateTime;
use App\Enums\SocialPostApproval;
use App\Enums\SocialPostStatus;
use App\Enums\SocialPostTargetStatus;
use App\Jobs\AddPublishedPostToSpaces;
use App\Jobs\PostFirstComment;
use App\Models\Concerns\HasSampleFlag;
use App\Models\Contracts\WorkspaceOwned;
use App\Notifications\SocialPostFailed;
use App\Services\DemoSocialProvider;
use App\Support\Media\MediaLinks;
use App\Support\PostVersions;
use Carbon\CarbonImmutable;
use Database\Factories\SocialPostFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property string $ulid
 * @property int $user_id
 * @property string $provider
 * @property string|null $client_platform web | android_app | android_twa (analytics)
 * @property string|null $provider_post_id
 * @property string $caption
 * @property array{keyword: string, mode: string, message: string, paused_at?: string|null}|null $auto_dm v10.5 Auto DM on comment
 * @property string $type
 * @property array{label: int, email: string, name: string, at: string}|null $first_yes the first of two yeses (App\Support\TwoYes)
 * @property array{link: int, at: string, by: string, version: string}|null $told what the client was emailed (App\Support\SilentYes)
 * @property array{state: string, text?: string, label?: int, note?: string|null, by?: string|null, at?: string|null}|null $idea asked before design (App\Support\Ideas)
 * @property list<string>|null $labels
 * @property array<int, array{url: string}>|null $media
 * @property CarbonImmutable|null $scheduled_at
 * @property SocialPostStatus $status
 * @property string|null $fail_reason
 * @property Carbon|null $failure_notified_at
 * @property array<string, mixed>|null $raw_payload
 * @property SocialPostApproval|null $approval
 * @property string|null $approval_by
 * @property CarbonImmutable|null $approval_at
 * @property CarbonImmutable|null $review_requested_at
 * @property bool $is_demo sample data (App\Support\SampleData)
 */
class SocialPost extends Model implements WorkspaceOwned
{
    /** @use HasFactory<SocialPostFactory> */
    use HasFactory;

    use HasSampleFlag;

    /** v1.32: the approval value before the current update, and whether this save is an update (not columns). */
    public ?string $approvalBefore = null;

    public bool $approvalUpdate = false;

    /** One-shot: approval changes in the save under way (consumed in saved). */
    public bool $approvalChanging = false;

    protected $fillable = [
        // Pre-generated in the controller so it can be sent to the provider
        // as external_id before the row exists.
        'ulid',
        'user_id',
        'provider',
        'client_platform',
        'provider_post_id',
        'caption',
        'type',
        'labels',
        'media',
        'scheduled_at',
        'status',
        'fail_reason',
        'raw_payload',
        'approval',
        'approval_by',
        'approval_at',
        'review_requested_at',
        'first_comment',
        'auto_dm',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'media' => 'array',
            // UTC wall time in the column, read as UTC (not Asia/Jakarta).
            'scheduled_at' => UtcDateTime::class,
            'failure_notified_at' => 'datetime',
            'status' => SocialPostStatus::class,
            'raw_payload' => 'array',
            'approval' => SocialPostApproval::class,
            'labels' => 'array',
            'approval_at' => 'datetime',
            'review_requested_at' => 'datetime',
            // v10.5 Auto DM on comment: {keyword, mode, message, paused_at?}
            'auto_dm' => 'array',
            // Two approvers: {email, name, at} of the one who said yes already (App\Support\TwoYes).
            'first_yes' => 'array',
            'told' => 'array',
            // A draft's idea, asked about before it is designed (App\Support\Ideas).
            'idea' => 'array',
        ];
    }

    /** Waiting on a yes, so not yet at the provider. */
    public function held(): bool
    {
        return $this->approval?->held() ?? false;
    }

    /**
     * @return HasMany<SocialPostComment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(SocialPostComment::class)->whereNull('parent_id')->oldest();
    }

    /**
     * The approval links this post is on — usually one, sometimes several.
     *
     * @return BelongsToMany<SocialApprovalLink, $this>
     */
    public function approvalLinks(): BelongsToMany
    {
        return $this->belongsToMany(SocialApprovalLink::class, 'social_approval_link_post');
    }

    /**
     * Assign a public ULID on creation.
     */
    protected static function booted(): void
    {
        static::creating(function (self $post): void {
            $post->ulid ??= (string) str()->ulid();
            // Which relay holds it; ids mean nothing to the other one.
            $post->provider ??= (string) config('services.social.provider');
        });

        // v1.32: where approval stood before this save (read in saved below).
        static::creating(function (self $post): void {
            $post->approvalUpdate = false;
            $post->approvalBefore = null;
            $post->approvalChanging = true;
        });
        static::updating(function (self $post): void {
            $post->approvalUpdate = true;
            // A yes, and what a client was told, were for the post as it was. In the
            // database, not on this copy: it may have been loaded before the yes.
            if ($post->isDirty(['caption', 'media', 'type', 'scheduled_at', 'first_comment', 'approval'])) {
                self::query()->whereKey($post->getKey())->update(['first_yes' => null, 'told' => null]);
                $post->setAttribute('first_yes', null)->setAttribute('told', null)->syncOriginalAttributes(['first_yes', 'told']);
            }
            $post->approvalChanging = $post->isDirty('approval');
            $raw = $post->getRawOriginal('approval');
            $post->approvalBefore = $raw instanceof SocialPostApproval ? $raw->value : (is_string($raw) ? $raw : null);
        });

        // Keep social_post_files in step with the media URLs (Media v2).
        static::saved(function (self $post): void {
            // v1.32 Version history: each time the client is asked (again).
            $changing = $post->approvalChanging;
            $post->approvalChanging = false;
            $attrs = $post->getAttributes();
            if (array_key_exists('approval', $attrs) && ! ($attrs['is_demo'] ?? false) && $post->approval === SocialPostApproval::Client
                && $changing) {
                $before = $post->approvalUpdate ? $post->approvalBefore : null;
                $kind = in_array($before, [SocialPostApproval::Revision->value, SocialPostApproval::Approved->value], true) ? 'resent' : 'sent';
                $userId = auth()->id();
                DB::afterCommit(fn () => ($fresh = self::query()->find($post->id)) === null ? null : PostVersions::record($fresh, $kind, $userId));
            }
            if ($post->wasRecentlyCreated || $post->wasChanged('media')) {
                MediaLinks::sync($post);
            }
            // v7 "Also add to": land in its Galleries / Blogs once it is out.
            if (($post->wasRecentlyCreated || $post->wasChanged('status')) && $post->status === SocialPostStatus::Published
                && ! $post->wasRecentlyCreated
                && DB::table('social_post_space')->where('social_post_id', $post->id)->whereNull('added_at')->exists()) {
                AddPublishedPostToSpaces::dispatch($post->id)->afterCommit();
            }
            // v10.2 First comment: once it is out, on IG / FB / LinkedIn.
            if (! $post->wasRecentlyCreated && $post->wasChanged('status') && $post->status === SocialPostStatus::Published
                && trim((string) $post->first_comment) !== '') {
                PostFirstComment::dispatch($post->id)->afterCommit();
            }
        });
    }

    public function workspaceUserId(): ?int
    {
        return $this->user_id;
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * v10.5 Auto DMs this post's rule sent.
     *
     * @return HasMany<SocialAutoDm, $this>
     */
    public function autoDms(): HasMany
    {
        return $this->hasMany(SocialAutoDm::class);
    }

    /**
     * v1.32 Version history, newest first.
     *
     * @return HasMany<SocialPostVersion, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(SocialPostVersion::class)->orderByDesc('version');
    }

    /**
     * @return HasMany<SocialPostTarget, $this>
     */
    public function targets(): HasMany
    {
        return $this->hasMany(SocialPostTarget::class);
    }

    /**
     * Fold the per-target results back into one post status, once every
     * target is terminal: any success makes the post Published, none makes
     * it Failed with the first target's reason.
     */
    public function recomputeFromTargets(): void
    {
        $targets = $this->targets()->get();

        if ($targets->isEmpty()
            || $targets->contains(fn (SocialPostTarget $t) => $t->status === SocialPostTargetStatus::Pending)) {
            return;
        }

        $anyPublished = $targets->contains(
            fn (SocialPostTarget $t) => $t->status === SocialPostTargetStatus::Published,
        );

        $wasFailed = $this->status === SocialPostStatus::Failed;

        $this->update($anyPublished
            ? ['status' => SocialPostStatus::Published, 'fail_reason' => null]
            : [
                'status' => SocialPostStatus::Failed,
                'fail_reason' => $targets->firstWhere('fail_reason', '!=', null)?->fail_reason,
            ]);

        // Only on the transition into Failed — webhook retries recompute
        // again and must not notify twice — and only if the owner was not
        // already told this attempt missed its time (one email per post).
        // The demo channel's "nothing is posted" is not news worth an email.
        if (! $anyPublished && ! $wasFailed && $this->provider !== DemoSocialProvider::NAME && $this->claimFailureNotice()) {
            $this->user->notify(new SocialPostFailed($this));
        }
    }

    /**
     * Claim the one missed-or-failed email for this post: true for exactly
     * one caller, in one conditional update, so two scheduler runs or a
     * webhook retry can never send it twice. A retry clears the claim.
     */
    public function claimFailureNotice(): bool
    {
        return self::query()->whereKey($this->getKey())->whereNull('failure_notified_at')
            ->update(['failure_notified_at' => now()]) === 1;
    }

    /**
     * Which version of the post this is: everything a yes is about. An
     * approver answers the version their page showed, not one saved since.
     */
    public function fingerprint(): string
    {
        // A library file by its id: its signed link changes, the picture does not.
        $same = fn (mixed $url): mixed => is_string($url) ? (MediaLinks::fileUlid($url) ?? $url) : $url;
        $media = array_map(fn (mixed $m): mixed => is_array($m)
            ? [$same($m['url'] ?? null), $same($m['thumbnail_url'] ?? null), array_diff_key($m, ['url' => 0, 'thumbnail_url' => 0])] : $m, $this->media ?? []);

        return sha1((string) json_encode([
            $this->caption, $media, $this->type, $this->first_comment, $this->scheduled_at?->getTimestamp(),
            $this->loadMissing('targets')->targets->sortBy('social_account_id')->map(fn ($t) => [$t->social_account_id, $t->configuration])->values()->all(),
        ]));
    }
}
