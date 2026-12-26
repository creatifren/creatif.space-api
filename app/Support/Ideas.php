<?php

namespace App\Support;

use App\Enums\SocialPostStatus;
use App\Models\ClientLabel;
use App\Models\SocialApprovalLink;
use App\Models\SocialPost;
use App\Models\User;
use App\Notifications\IdeasAnswered;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * "Approve the plan first" (Rizal 26 Dec 2026): the owner sends a client the
 * words of some drafts, the client says yes or no to each, and only then are
 * they designed. A yes here approves nothing: the finished post is asked about
 * as always. Only drafts, only on the client's Share plan, only while the draft
 * is on one of the client's accounts.
 */
final class Ideas
{
    public const ASKED = 'asked';

    public const YES = 'yes';

    public const NO = 'no';

    public const MAX = 50;

    /**
     * Drafts the client was asked about, in the order they were made.
     *
     * @return Collection<int, SocialPost>
     */
    public static function on(ClientLabel $label): Collection
    {
        $accounts = $label->accounts()->pluck('social_accounts.id');

        return $accounts->isEmpty() ? collect() : SocialPost::query()->real()
            ->where('user_id', $label->user_id)
            ->where('status', SocialPostStatus::Draft)
            ->whereNotNull('idea')
            ->whereHas('targets', fn ($q) => $q->whereIn('social_account_id', $accounts))
            ->with('targets.account:id,ulid,platform,username')
            ->orderBy('id')->limit(200)->get()
            ->filter(fn (SocialPost $p) => (int) ($p->idea['label'] ?? 0) === $label->id)->values();
    }

    /** The client's plan these drafts show on; null when it asks nobody. */
    public static function label(SocialApprovalLink $link): ?ClientLabel
    {
        return $link->kind === SocialApprovalLink::KIND_LABEL && $link->approver_email !== null && SharePlan::asks($link) ? $link->clientLabel : null;
    }

    /** @param  Collection<int, SocialPost>  $drafts */
    public static function ask(Collection $drafts, ClientLabel $label): void
    {
        foreach ($drafts as $draft) {
            // Asked again after a no, or with new words; a yes to these same words is not asked twice.
            if (($draft->idea['state'] ?? null) === self::YES && (int) $draft->idea['label'] === $label->id && ($draft->idea['text'] ?? null) === $draft->caption) {
                continue;
            }
            $draft->forceFill(['idea' => ['state' => self::ASKED, 'text' => $draft->caption, 'label' => $label->id, 'note' => null, 'by' => null, 'at' => CarbonImmutable::now()->toIso8601String()]])->saveQuietly();
        }
    }

    public static function answer(SocialPost $draft, SocialApprovalLink $link, User $approver, string $answer, ?string $note): void
    {
        $note = trim((string) $note);
        $draft->forceFill(['idea' => [
            'state' => $answer, 'text' => $draft->idea['text'] ?? $draft->caption, 'label' => $link->client_label_id, 'note' => $note === '' ? null : mb_substr($note, 0, 500),
            'by' => $approver->name ?: explode('@', $approver->email)[0], 'at' => CarbonImmutable::now()->toIso8601String(),
        ]])->saveQuietly();

        // The owner hears once, when nothing is left to answer.
        $all = self::on($link->clientLabel);
        if ($answer !== self::ASKED && $all->every(fn (SocialPost $p) => $p->idea['state'] !== self::ASKED)) {
            $link->user->notify(new IdeasAnswered($link, $approver->name ?: explode('@', $approver->email)[0],
                $all->where(fn (SocialPost $p) => $p->idea['state'] === self::YES)->count(), $all->where(fn (SocialPost $p) => $p->idea['state'] === self::NO)->count()));
        }
    }

    /** @return array{state: string, note: string|null, by: string|null, at: string|null, changed: bool}|null for the owner */
    public static function shown(SocialPost $post): ?array
    {
        $idea = isset($post->getAttributes()['idea']) ? $post->idea : null;

        return $idea === null ? null : ['state' => (string) $idea['state'], 'note' => $idea['note'] ?? null, 'by' => $idea['by'] ?? null, 'at' => $idea['at'] ?? null,
            // The draft says something else now than what they answered.
            'changed' => isset($idea['text']) && $idea['text'] !== $post->caption];
    }

    /**
     * What the client sees: words and networks, never the draft's files.
     *
     * @return array<string, mixed>
     */
    public static function forClient(SocialPost $post): array
    {
        return [
            'id' => $post->ulid,
            // The words they were asked about, not what the draft became since.
            'text' => (string) ($post->idea['text'] ?? $post->caption),
            'state' => (string) $post->idea['state'],
            'note' => $post->idea['note'] ?? null,
            'channels' => $post->targets->map(fn ($t) => ['platform' => $t->account->platform->value, 'handle' => $t->account->username])->values()->all(),
        ];
    }
}
