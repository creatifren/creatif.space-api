<?php

namespace App\Models;

use App\Actions\Auth\RevokeUserAccess;
use App\Enums\NotificationType;
use App\Enums\SubscriptionStatus;
use App\Enums\UserStatus;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property string $ulid
 * @property string $name
 * @property string $email
 * @property string|null $google_id
 * @property string|null $apple_id
 * @property string|null $apple_refresh_token Sign in with Apple, kept only to end it (AppleTokens)
 * @property string|null $avatar_url
 * @property array<string, string>|null $signup_attribution
 * @property string $locale
 * @property bool $insight_monthly_email
 * @property string|null $insight_monthly_sent_for
 * @property string $theme
 * @property UserStatus $status
 * @property bool $is_staff
 * @property \Illuminate\Support\Carbon|null $internal_at
 * @property string|null $internal_note
 * @property bool $is_directory_reviewer
 * @property CarbonImmutable|null $email_verified_at
 * @property CarbonImmutable|null $onboarded_at
 * @property CarbonImmutable|null $tour_seen_at
 * @property CarbonImmutable|null $suspended_at
 * @property string|null $suspended_reason
 * @property CarbonImmutable|null $deletion_requested_at
 * @property int $storage_blocks Legacy: blocks rented before Media v2 removed rental (record only)
 * @property CarbonImmutable|null $storage_rental_ended_at
 * @property array<string, mixed>|null $social_settings
 * @property CarbonImmutable|null $created_at
 * @property string|null $timezone IANA zone (weekly digest)
 * @property string|null $weekly_digest_sent_on Y-m-d, the local Monday the last digest was for
 * @property-read Handle|null $handle
 * @property-read Profile|null $profile
 */
class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'google_id',
        'apple_id',
        'avatar_url',
        'locale',
        'theme',
        // Monthly Insight email (opt-in, Pro / Max owners).
        'insight_monthly_email',
        'client_reports_enabled',
        'report_send_day',
        'report_send_time',
        'report_from_name',
        'business_name',
        'week_start',
        'time_format',
        // IANA zone for the weekly digest (Monday 08:00 there); null = the app's.
        'timezone',
        'weekly_digest_sent_on',
        // Managed from the Filament admin panel only — API requests never
        // mass-assign these (API input is whitelisted per endpoint).
        'status',
        'suspended_at',
        'suspended_reason',
        'is_staff',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'google_id',
        'apple_id',
        'apple_refresh_token',
        'password',
        'remember_token',
        'signup_next_path',
        // First-touch attribution (SignupAttribution): support and analytics only.
        'signup_attribution',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'onboarded_at' => 'datetime',
            'tour_seen_at' => 'datetime',
            'whats_new_seen_at' => 'datetime',
            'suspended_at' => 'datetime',
            'deletion_requested_at' => 'datetime',
            'is_staff' => 'boolean',
            'internal_at' => 'datetime',
            'is_directory_reviewer' => 'boolean',
            'insight_monthly_email' => 'boolean',
            'client_reports_enabled' => 'boolean',
            'push_enabled' => 'boolean',
            'report_send_day' => 'integer',
            'storage_blocks' => 'integer',
            'storage_rental_ended_at' => 'datetime',
            'social_settings' => 'array',
            'signup_attribution' => 'array',
            'password' => 'hashed',
            'apple_refresh_token' => 'encrypted',
            'status' => UserStatus::class,
        ];
    }

    /**
     * @return HasOne<Handle, $this>
     */
    public function handle(): HasOne
    {
        return $this->hasOne(Handle::class);
    }

    /**
     * @return HasOne<Profile, $this>
     */
    public function profile(): HasOne
    {
        return $this->hasOne(Profile::class);
    }

    /**
     * @return HasMany<SocialAccount, $this>
     */
    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    /**
     * Client labels (v7): the owner's clients, put on social accounts.
     *
     * @return HasMany<ClientLabel, $this>
     */
    public function clientLabels(): HasMany
    {
        return $this->hasMany(ClientLabel::class);
    }

    /**
     * @return HasMany<SocialPost, $this>
     */
    public function socialPosts(): HasMany
    {
        return $this->hasMany(SocialPost::class);
    }

    /**
     * @return HasMany<File, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(File::class);
    }

    /**
     * @return HasMany<Space, $this>
     */
    public function spaces(): HasMany
    {
        return $this->hasMany(Space::class);
    }

    /**
     * @return HasMany<Transfer, $this>
     */
    public function transfers(): HasMany
    {
        return $this->hasMany(Transfer::class);
    }

    /**
     * The five push switches (v10.8), each default on: approved, changes,
     * post_problem, channel, credits. Kept in social_settings.push_events.
     *
     * @return array<string, bool>
     */
    public function pushEvents(): array
    {
        $saved = (array) (($this->social_settings ?? [])['push_events'] ?? []);
        $out = [];
        foreach (\App\Notifications\NotificationChannels::PUSH_EVENTS as $event) {
            $out[$event] = (bool) ($saved[$event] ?? true);
        }

        return $out;
    }

    public function pushWants(string $event): bool
    {
        return $this->pushEnabled() && ($this->pushEvents()[$event] ?? false);
    }

    /** The "Push notifications" switch (users.push_enabled, default on). */
    public function pushEnabled(): bool
    {
        return (bool) ($this->attributes['push_enabled'] ?? true);
    }

    /**
     * Phones registered for push (FCM).
     *
     * @return HasMany<DeviceToken, $this>
     */
    public function deviceTokens(): HasMany
    {
        return $this->hasMany(DeviceToken::class);
    }

    /**
     * @return HasMany<NotificationPreference, $this>
     */
    public function notificationPreferences(): HasMany
    {
        return $this->hasMany(NotificationPreference::class);
    }

    /**
     * @return HasMany<Subscription, $this>
     */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /**
     * @return HasMany<WalletTransaction, $this>
     */
    public function walletTransactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class);
    }

    /**
     * @return HasMany<Withdrawal, $this>
     */
    public function withdrawals(): HasMany
    {
        return $this->hasMany(Withdrawal::class);
    }

    /**
     * The seats on this person's own Team plan.
     *
     * @return HasMany<TeamMember, $this>
     */
    public function teamMembers(): HasMany
    {
        return $this->hasMany(TeamMember::class, 'owner_id');
    }

    /**
     * Their side of the affiliate program, if they applied at all.
     *
     * @return HasOne<Affiliate, $this>
     */
    public function affiliate(): HasOne
    {
        return $this->hasOne(Affiliate::class);
    }

    /**
     * How this person came to be a customer — null for almost everyone.
     *
     * @return HasOne<Referral, $this>
     */
    public function referral(): HasOne
    {
        return $this->hasOne(Referral::class, 'referred_user_id');
    }

    /**
     * The subscription that entitles this user to a paid plan right now —
     * active, trialing, or inside the grace window after a missed payment.
     */
    public function activeSubscription(): ?Subscription
    {
        return $this->subscriptions()
            ->entitled()
            // A cancelled trial is Free the moment it ends, not when the
            // daily job or Creem's event gets round to marking it.
            ->where(fn ($q) => $q->where('status', '!=', SubscriptionStatus::Trialing)
                ->orWhereNull('cancelled_at')
                ->orWhere('current_period_end', '>', now()))
            ->with('plan')
            // A running staff comp wins over a paid plan bought during it.
            ->orderByRaw('CASE WHEN plan_source = ? THEN 0 ELSE 1 END', [Subscription::SOURCE_STAFF_COMP])
            ->latest('id')
            ->first();
    }

    /**
     * This person's plan. Derived, never stored: no active subscription is
     * exactly what Free means.
     *
     * Not memoised on purpose — one indexed lookup is cheap, and a cached
     * plan goes stale the moment a payment or the daily expiry job moves
     * the subscription underneath it.
     */
    public function plan(): Plan
    {
        $subscription = $this->activeSubscription();

        return $subscription === null ? Plan::free() : $subscription->plan;
    }

    /**
     * Does this user want `$type` on `$channel` ("email" or "bell")?
     * No stored row means yes: a new notification type starts switched on.
     */
    public function wants(NotificationType $type, string $channel): bool
    {
        $preference = $this->notificationPreferences
            ->firstWhere('type', $type);

        if ($preference === null) {
            return true;
        }

        return $channel === 'email'
            ? $preference->email_enabled
            : $preference->bell_enabled;
    }

    /**
     * Assign a public ULID on creation.
     */
    protected static function booted(): void
    {
        static::creating(function (self $user): void {
            $user->ulid ??= (string) str()->ulid();
        });

        // Account deletion (soft or hard) takes every way into the account
        // and its MCP trail with it: API keys (Sanctum), OAuth access /
        // refresh tokens and auth codes (Passport), OAuth clients the user
        // owns, and MCP audit logs. None of these tables cascades from a
        // soft delete, and the token tables have no foreign key at all.
        static::deleting(function (self $user): void {
            RevokeUserAccess::run($user);
            McpAuditLog::query()->where('user_id', $user->id)->delete();
        });
    }

    /**
     * Route model binding uses the public ULID, never the internal id.
     */
    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    /**
     * Only internal staff may reach the Filament admin panel.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->is_staff && $this->status === UserStatus::Active;
    }
}
