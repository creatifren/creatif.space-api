<?php

namespace App\Support;

use App\Enums\SocialPostApproval;
use App\Models\ClientLabel;
use App\Models\SocialAccount;
use App\Models\SocialApprovalLink;
use App\Models\SocialPost;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Share plan (prototype v1.32, Rizal 19 Dec 23:39): one fixed link per label
 * (all its accounts) or per account — creatif.space/{handle}/{slug}. It is a
 * Content Plan link with no end (SocialApprovalLink kind label|account), so
 * every decision route (/a/{token}/…) works on it unchanged.
 *
 * - Scheduled posts show by themselves, drafts never; published posts of
 *   the last PAST_DAYS stay visible (what went out).
 * - One switch, "Ask for approval" (share_ask): off = view only.
 * - Only the approver (or someone in the owner's workspace) opens it, after
 *   signing in — the slug can be guessed, so the sign-in is the lock.
 * - A post not approved answer_hours (24) before its time does not go out;
 *   one sent at short notice can be approved until its time
 *   (ExpireUnapprovedPosts, ApprovalDeadline).
 */
final class SharePlan
{
    /** Published posts this far back stay on the link. */
    public const PAST_DAYS = 30;

    public const SLUG_RULE = '/^[a-z0-9](?:[a-z0-9-]{1,28})[a-z0-9]$/';

    /** The live Share plan link of a label or an account, made on first use. */
    public static function linkFor(ClientLabel|SocialAccount $target): SocialApprovalLink
    {
        $existing = self::existing($target);
        if ($existing !== null) {
            return $existing;
        }

        return DB::transaction(function () use ($target): SocialApprovalLink {
            $owner = User::query()->findOrFail($target->user_id);
            $slug = self::ensureSlug($target);
            $isLabel = $target instanceof ClientLabel;
            if (self::startsViewOnly($target)) {
                $target->forceFill(['share_ask' => false])->save();
            }

            $link = SocialApprovalLink::create([
                'user_id' => $owner->id,
                'kind' => $isLabel ? SocialApprovalLink::KIND_LABEL : SocialApprovalLink::KIND_ACCOUNT,
                'slug' => $slug,
                'answer_hours' => 24,
                'client_label_id' => $isLabel ? $target->id : null,
                'scope_account_ids' => $isLabel ? null : [$target->id],
                'scope_timezone' => $owner->timezone ?? config('app.timezone'),
                // The client never sees the label's name (live rule), only the
                // owner's name and the account handles.
                'title' => $isLabel ? null : ('@'.ltrim((string) $target->username, '@')),
                'client_name' => $isLabel ? $target->name : null,
                'approver_email' => self::approverEmail($target),
                'second_approver_email' => self::secondEmail($target),
                'reminders_enabled' => false,
            ]);
            $link->forceFill(['is_demo' => (bool) ($target->getAttributes()['is_demo'] ?? false)])->saveQuietly();

            return $link;
        });
    }

    public static function existing(ClientLabel|SocialAccount $target): ?SocialApprovalLink
    {
        $query = SocialApprovalLink::query()->where('user_id', $target->user_id)->whereNull('revoked_at');

        return $target instanceof ClientLabel
            ? $query->where('kind', SocialApprovalLink::KIND_LABEL)->where('client_label_id', $target->id)->latest('id')->first()
            // Few per user: filtered here (JSON contains differs per database).
            : $query->where('kind', SocialApprovalLink::KIND_ACCOUNT)->latest('id')->get()
                ->first(fn (SocialApprovalLink $l) => in_array($target->id, array_map('intval', (array) $l->scope_account_ids), true));
    }

    /**
     * Post settings › "Ask for approval on new shared plans" is off and this
     * plan was never shared: its first link starts view only. After that the
     * plan's own switch decides, so a link made again keeps it. Never while a
     * post on it already waits for the client: nobody could approve it then.
     */
    public static function startsViewOnly(ClientLabel|SocialAccount $target): bool
    {
        $settings = User::query()->find($target->user_id, ['id', 'social_settings'])?->social_settings;
        if (($settings['approval_default'] ?? true) !== false || self::everShared($target)) {
            return false;
        }
        $accountIds = $target instanceof ClientLabel
            ? DB::table('client_label_social_account')->where('client_label_id', $target->id)->pluck('social_account_id')->all()
            : [$target->id];

        return ! SocialPost::query()
            ->where('user_id', $target->user_id)
            ->whereIn('approval', [SocialPostApproval::Awaiting->value, SocialPostApproval::Client->value, SocialPostApproval::Revision->value])
            ->whereHas('targets', fn ($q) => $q->whereIn('social_account_id', $accountIds))
            ->exists();
    }

    /** What the label's Ask for approval switch is, or will start on. */
    public static function labelAsks(ClientLabel $label): bool
    {
        return (bool) ($label->getAttributes()['share_ask'] ?? true) && ! self::startsViewOnly($label);
    }

    /**
     * The client who approves this post before it goes out, or null. The same
     * rule as the app's Compose (askingLabel in lib/n/compose-api.ts): the
     * first client by name on any of its accounts that has an approver and
     * whose plan asks for approval. Never the sample client.
     */
    public static function askingLabel(SocialPost $post): ?ClientLabel
    {
        return self::askingLabelOn($post->targets()->pluck('social_account_id')->all());
    }

    /**
     * The same, for some accounts only (a retry sends the failed ones).
     *
     * @param  array<int, int|string>  $accountIds
     */
    public static function askingLabelOn(array $accountIds): ?ClientLabel
    {
        return self::askingOn($accountIds)->first();
    }

    /** The client who approves this post, when it is the only one on its accounts who approves. */
    public static function onlyAskingLabel(SocialPost $post): ?ClientLabel
    {
        $asking = self::askingOn($post->targets()->pluck('social_account_id')->all());

        return $asking->count() === 1 ? $asking->first() : null;
    }

    /**
     * Every client who approves on the accounts of this post, by name.
     *
     * @return Collection<int, ClientLabel>
     */
    public static function askingLabels(SocialPost $post): Collection
    {
        return self::askingOn($post->targets()->pluck('social_account_id')->all());
    }

    /**
     * Every client who approves first on any of these accounts, by name.
     *
     * @param  array<int, int|string>  $accountIds
     * @return Collection<int, ClientLabel>
     */
    private static function askingOn(array $accountIds): Collection
    {
        return ClientLabel::query()->real()
            ->whereNotNull('approver_email')->where('approver_email', '!=', '')
            ->whereHas('accounts', fn ($q) => $q->whereIn('social_accounts.id', $accountIds))
            ->orderBy('name')->orderBy('id')->get()
            ->filter(fn (ClientLabel $label) => self::labelAsks($label))->values();
    }

    /**
     * The client who approves first on these accounts, when $email is not
     * theirs; null when it is, or when nobody has to approve. Only that one
     * client counts, not another one on the same accounts.
     *
     * @param  array<int, int|string>  $accountIds
     */
    public static function clientOtherThan(array $accountIds, ?string $email): ?ClientLabel
    {
        $first = self::askingLabelOn($accountIds);

        return $first === null || self::isApprover($first, $email) ? null : $first;
    }

    private static function isApprover(ClientLabel $label, ?string $email): bool
    {
        $email = mb_strtolower(trim((string) $email));

        return $email !== '' && in_array($email, [mb_strtolower(trim((string) $label->approver_email)), mb_strtolower(trim((string) $label->second_approver_email))], true);
    }

    /** Kept in a held post's raw_payload (empty until the relay has it): the client a connected app held it for. */
    private const WAITS_FOR = 'waits_for';

    /** @return array<string, string> raw_payload for a post held for this client */
    public static function waitsFor(ClientLabel $label): array
    {
        return [self::WAITS_FOR => $label->ulid];
    }

    /**
     * May this link's approver answer for this post? A post a connected app
     * held for a client is answered by that client only, on whichever link
     * it shows: a plan to somebody else can hold it too. Everything held in
     * the app is as before, and so is a post whose client is gone or no
     * longer approves.
     */
    public static function mayAnswer(SocialApprovalLink $link, SocialPost $post): bool
    {
        $client = $post->raw_payload[self::WAITS_FOR] ?? null;
        $label = is_string($client) ? ClientLabel::query()->real()->where('ulid', $client)->first() : null;

        return $label === null || (string) $label->approver_email === '' || ! self::labelAsks($label)
            || self::isApprover($label, $link->approver_email);
    }

    /**
     * The owner sends these posts to somebody by hand, in the app: their choice.
     *
     * @param  iterable<int>  $postIds
     */
    public static function releaseFromClient(iterable $postIds): void
    {
        SocialPost::query()->whereIn('id', collect($postIds)->all())->whereNull('provider_post_id')
            ->whereNotNull('raw_payload->'.self::WAITS_FOR)->update(['raw_payload' => null]);
    }

    /**
     * Who a post waits for, for the owner's connected app. With the plan's
     * link once there is one.
     *
     * @return array{client_id: string, client: string, approver: string, share_url?: string|null}
     */
    public static function approvalInfo(ClientLabel $label, ?SocialApprovalLink $link = null): array
    {
        return [
            'client_id' => $label->ulid,
            'client' => $label->name,
            'approver' => $label->approver_name ?: (string) $label->approver_email,
            ...($link === null ? [] : ['share_url' => self::url($link->loadMissing('user.handle'))]),
        ];
    }

    private static function everShared(ClientLabel|SocialAccount $target): bool
    {
        $query = SocialApprovalLink::query()->where('user_id', $target->user_id);

        return $target instanceof ClientLabel
            ? $query->where('kind', SocialApprovalLink::KIND_LABEL)->where('client_label_id', $target->id)->exists()
            : $query->where('kind', SocialApprovalLink::KIND_ACCOUNT)->get()
                ->contains(fn (SocialApprovalLink $l) => in_array($target->id, array_map('intval', (array) $l->scope_account_ids), true));
    }

    /** The label's or account's slug, given one from its name if it has none. */
    public static function ensureSlug(ClientLabel|SocialAccount $target): string
    {
        $field = $target instanceof ClientLabel ? 'slug' : 'share_slug';
        $current = $target->getAttribute($field);
        if (is_string($current) && $current !== '') {
            return $current;
        }

        $base = $target instanceof ClientLabel
            ? (string) $target->name
            : ((string) $target->username).'-'.$target->platform->value;
        $slug = self::freeSlug((int) $target->user_id, $base, $target);
        $target->forceFill([$field => $slug])->saveQuietly();

        return $slug;
    }

    /** A slug from free text: a-z 0-9 -, 3–30, not taken by this user. */
    public static function freeSlug(int $userId, string $text, ClientLabel|SocialAccount|null $except = null): string
    {
        $base = trim(Str::of(Str::ascii($text))->lower()->replaceMatches('/[^a-z0-9]+/', '-')->trim('-')->value(), '-');
        $base = rtrim(mb_substr($base, 0, 26), '-');
        if (mb_strlen($base) < 3) {
            $base = 'plan-'.Str::lower(Str::random(4));
        }
        $slug = $base;
        $n = 2;
        while (self::taken($userId, $slug, $except)) {
            $slug = $base.'-'.$n++;
        }

        return $slug;
    }

    /** Is creatif.space/{handle}/{slug} already used by a label, an account or a Space? */
    public static function taken(int $userId, string $slug, ClientLabel|SocialAccount|null $except = null): bool
    {
        return ClientLabel::query()->where('user_id', $userId)->where('slug', $slug)
            ->when($except instanceof ClientLabel, fn ($q) => $q->whereKeyNot($except->id))->exists()
            || SocialAccount::query()->where('user_id', $userId)->where('share_slug', $slug)
                ->when($except instanceof SocialAccount, fn ($q) => $q->whereKeyNot($except->id))->exists()
            || DB::table('spaces')->where('user_id', $userId)->where('slug', $slug)->exists();
    }

    /** The label's approver; for one account, the approver of its first label that has one. */
    public static function approverEmail(ClientLabel|SocialAccount $target): ?string
    {
        if ($target instanceof ClientLabel) {
            return $target->approver_email;
        }

        return $target->clientLabels()->whereNotNull('approver_email')
            // The sample client's made-up approver never gets a real account's plan.
            ->when(! ($target->getAttributes()['is_demo'] ?? false), fn ($q) => $q->where('client_labels.is_demo', false))
            ->orderBy('client_labels.id')->value('approver_email');
    }

    /** A label's second approver, when it is somebody else than the first. */
    public static function secondEmail(ClientLabel|SocialAccount $target): ?string
    {
        if (! $target instanceof ClientLabel) {
            return null;
        }
        $second = mb_strtolower(trim((string) $target->second_approver_email));

        return $second === '' || $target->approver_email === null || $second === mb_strtolower(trim($target->approver_email)) ? null : $second;
    }

    /**
     * Keep the link in step with its label or account (slug, approver, name).
     *
     * @param  bool  $approver  false: only the rest changed, so an approver the link got by itself stays
     */
    public static function sync(ClientLabel|SocialAccount $target, bool $approver = true): void
    {
        $link = self::existing($target);
        if ($link === null) {
            return;
        }
        $isLabel = $target instanceof ClientLabel;
        $email = self::approverEmail($target) ?? ($approver ? null : $link->approver_email);
        $second = $email === null ? null : self::secondEmail($target);
        // The old second approver may still hold the address too.
        $dropped = $link->second_approver_email !== null && $second !== $link->second_approver_email;
        if ($dropped && $email === $link->approver_email) {
            $token = Str::random(40);
            $link->forceFill(['token' => $token, 'token_hash' => SocialApprovalLink::hashToken($token), 'calendar_version' => $link->calendarVersion() + 1]);
        }
        if ($email !== $link->approver_email) {
            if ($link->approver_email !== null) {
                // The one who had it may still have the old address (/a/{token}, the
                // calendar feed), and an emptied link belongs to the first who decides.
                $token = Str::random(40);
                $link->forceFill([
                    'token' => $token,
                    'token_hash' => SocialApprovalLink::hashToken($token),
                    // The feed names the address in every event, so its old URL ends too.
                    'calendar_version' => $link->calendarVersion() + 1,
                ]);
            }
            // Someone else approves from now on (or somebody at last): asked
            // from this moment (askingSince), and invited like on a new link.
            $link->forceFill([
                'approver_bound_at' => $email === null ? null : now(),
                'reminded_at' => null,
                'last_reminded_at' => null,
                'opened_at' => null,
            ]);
        }
        $link->forceFill([
            'slug' => $isLabel ? $target->slug : $target->share_slug,
            'approver_email' => $email,
            'second_approver_email' => $second,
            // "No answer means yes" was agreed with one person, on the owner's offer.
            ...($email !== null && $email === ($link->getAttributes()['silent_yes_by'] ?? null) && $second === null && $isLabel && ($target->getAttributes()['silent_yes'] ?? false) && ($target->getAttributes()['share_ask'] ?? true) ? [] : ['silent_yes_at' => null, 'silent_yes_by' => null]),
            'client_name' => $isLabel ? $target->name : $link->client_name,
        ])->save();
    }

    /**
     * A label changed: its own link, and the links its accounts have by
     * themselves (their approver is the label's).
     *
     * An account link keeps an approver this label never gave it (the first
     * person who decided on an open link): it is only replaced, not emptied.
     *
     * @param  list<int>  $alsoAccounts  accounts that were on it until now
     * @param  string|null  $before  the label's approver until now
     */
    public static function syncLabel(ClientLabel $label, array $alsoAccounts = [], ?string $before = null): void
    {
        self::sync($label, approver: $before !== $label->approver_email);
        $ids = array_unique([...$alsoAccounts, ...$label->accounts()->pluck('social_accounts.id')->all()]);
        SocialAccount::query()->where('user_id', $label->user_id)->whereIn('id', $ids)->get()
            ->each(fn (SocialAccount $account) => self::syncAccount($account, [$before, $label->approver_email]));
    }

    /**
     * A client is removed: its approver loses access (Rizal, 24 Dec 2026).
     * The label's own link ends; a link of one of its accounts that this
     * approver had goes to the approver of another client on the account, or
     * to nobody yet. Older lists and Content Plan links stay as they are.
     */
    public static function removeLabel(ClientLabel $label): void
    {
        DB::transaction(function () use ($label): void {
            $email = $label->approver_email;
            $accounts = SocialAccount::query()->where('user_id', $label->user_id)
                ->whereIn('id', $label->accounts()->pluck('social_accounts.id'))->get();

            SocialApprovalLink::query()->where('client_label_id', $label->id)
                ->where('kind', SocialApprovalLink::KIND_LABEL)->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);
            $label->delete();

            $accounts->each(fn (SocialAccount $account) => self::syncAccount($account, [$email]));
        });
    }

    /**
     * The link of one account after its clients changed. An approver none of
     * those clients gave it (the first person who decided on an open link) is
     * only replaced, never emptied.
     *
     * @param  array<int, string|null>  $theirs  approvers its clients had until now, or have
     */
    public static function syncAccount(SocialAccount $account, array $theirs): void
    {
        $has = self::existing($account)?->approver_email;
        if ($has !== null && ! in_array($has, $theirs, true) && self::approverEmail($account) === null) {
            return;
        }
        self::sync($account);
    }

    /** Ask for approval on this link? (off = view only) */
    public static function asks(SocialApprovalLink $link): bool
    {
        if (! $link->isShare()) {
            return true;
        }

        return $link->kind === SocialApprovalLink::KIND_LABEL
            ? (bool) (ClientLabel::query()->whereKey($link->client_label_id)->value('share_ask') ?? true)
            : (bool) (SocialAccount::query()->whereKey(self::accountIds($link)[0] ?? 0)->value('share_ask') ?? true);
    }

    /**
     * The accounts a Share plan covers right now (a label's change with it).
     *
     * @return list<int>
     */
    public static function accountIds(SocialApprovalLink $link): array
    {
        if ($link->kind === SocialApprovalLink::KIND_LABEL) {
            return DB::table('client_label_social_account')->where('client_label_id', $link->client_label_id)
                ->orderBy('social_account_id')->pluck('social_account_id')->map(fn ($id) => (int) $id)->values()->all();
        }

        return array_map('intval', $link->scope_account_ids ?? []);
    }

    public static function url(SocialApprovalLink $link): ?string
    {
        $handle = $link->user->handle?->name;
        if ($handle === null || $link->slug === null) {
            return null;
        }

        return rtrim((string) config('app.public_url'), '/').'/'.$handle.'/'.$link->slug;
    }

    /**
     * What the owner's app shows for a Share plan.
     *
     * @return array<string, mixed>
     */
    public static function toArray(SocialApprovalLink $link): array
    {
        $link->loadMissing('user.handle');

        return [
            'id' => $link->ulid,
            'kind' => $link->kind,
            'slug' => $link->slug,
            'url' => self::url($link),
            'title' => $link->kind === SocialApprovalLink::KIND_LABEL ? ($link->clientLabel->name ?? $link->client_name) : $link->title,
            'ask_for_approval' => self::asks($link),
            'answer_hours' => $link->answerHours(),
            'approver_email' => $link->approver_email,
            'second_approver_email' => $link->second_approver_email,
            'silent_yes' => SilentYes::toArray($link),
            'label_id' => $link->clientLabel?->ulid,
            'account_ids' => SocialAccount::query()->whereIn('id', self::accountIds($link))->orderBy('id')->pluck('ulid')->all(),
            'counts' => PlanScope::counts($link),
            'opened_at' => $link->opened_at?->toIso8601String(),
            'created_at' => $link->created_at?->toIso8601String(),
        ];
    }
}
