<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\SocialPostApproval;
use App\Enums\SocialPostStatus;
use App\Enums\UserStatus;
use App\Exceptions\AccountReconnectRequired;
use App\Exceptions\NotEnoughCredits;
use App\Exceptions\PublishPreflightFailed;
use App\Exceptions\ScheduleBeyondHorizon;
use App\Http\Controllers\Controller;
use App\Jobs\SendApprovedHeldPosts;
use App\Models\BlogPost;
use App\Models\File;
use App\Models\SocialApprovalDecision;
use App\Models\SocialApprovalLink;
use App\Models\SocialPost;
use App\Models\SocialPostComment;
use App\Models\User;
use App\Notifications\SocialPostDecided;
use App\Support\ApproverGate;
use App\Support\ApproverSignIn;
use App\Support\CommentPoints;
use App\Support\Credits;
use App\Support\Ideas;
use App\Support\InstagramExtras;
use App\Support\Media\MediaLinks;
use App\Support\PlanQuota;
use App\Support\PlanScope;
use App\Support\ProductEvents;
use App\Support\PublicFooter;
use App\Support\PublishFailure;
use App\Support\ScheduleHorizon;
use App\Support\SharePlan;
use App\Support\SilentYes;
use App\Support\SocialPostRelay;
use App\Support\TwoYes;
use App\Support\Workspace;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * creatif.space/a/{token} — the client's side. Looking needs only the token.
 * Deciding (approve, ask for changes, take back) needs the invited approver
 * signed in — ApproverGate: 401 sign_in_required, 403 approver_mismatch —
 * and every decision is written to social_approval_decisions. The typed
 * name is kept for display only. Comments stay open to the token holder.
 * Every action is scoped to the posts ON this link; a post id from anywhere
 * else 404s.
 *
 * Ladder, same as /r/{slug}: 404 unknown, 410 expired, 409 revoked.
 */
class PublicApprovalController extends Controller
{
    /** What the approver reads when a post has no time yet (needs_time). */
    /** Seconds an Approve-all sends in place before handing the rest to the queue. */
    public static float $syncBudget = 20.0;

    public const NEEDS_TIME = 'This post has no publish time yet, so it cannot be approved: approving would publish it at once. The sender has to set a time first.';

    /** The link this request resolved (postArray reads its rules). */
    private ?SocialApprovalLink $link = null;

    /** @var array<int, list<array<string, mixed>>> media per post id, primed for a page */
    private array $media = [];

    public function show(Request $request, string $token): JsonResponse
    {
        $link = $this->resolve($token);
        if ($link instanceof JsonResponse) {
            return $link;
        }

        // Filters inside the link (Content Plan views): a channel, and a date
        // range in the link's timezone. Never wider than the link itself.
        $filters = $request->validate([
            'channel' => ['sometimes', 'nullable', 'string', 'max:26'],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ]);

        $posts = PlanScope::filtered($link, $filters['channel'] ?? null, $filters['from'] ?? null, $filters['to'] ?? null)
            ->with(['targets.account', 'comments.replies'])
            ->orderBy('scheduled_at')
            ->limit(500)
            ->get()
            // In time order: a post sent "now" sits where it was made.
            ->sortBy(fn (SocialPost $p) => PlanScope::when($p)?->getTimestamp() ?? 0)
            ->values();
        $this->media = PlanScope::media($posts);

        ProductEvents::approvalLinkOpened($link, $posts->count(), $request);
        // v10 link card "opened": the first open by anyone but the owner
        // (the owner's own "See as client" does not count).
        if ($link->opened_at === null && ApproverGate::sessionUser($request)?->id !== $link->user_id) {
            $link->forceFill(['opened_at' => now()])->saveQuietly();
        }
        $documents = BlogPost::query()->where('social_approval_link_id', $link->id)->orderBy('id')->get();
        $counts = PlanScope::counts($link);
        // Blog posts on the link count toward the client's progress too.
        foreach ($documents as $d) {
            $counts['total']++;
            $key = match ($d->status) {
                'waiting' => PlanScope::STATE_WAITING,
                'changes_requested' => PlanScope::STATE_CHANGES,
                default => PlanScope::STATE_APPROVED,
            };
            $counts[$key] = ($counts[$key] ?? 0) + 1;
        }

        return response()->json(['data' => [
            'editor' => $link->user->name,
            'title' => $link->title,
            'expires_at' => $link->expires_at?->toIso8601String(),
            // The owner's plan, as public Spaces read it: the page hides its
            // footer slogan when branding is removed.
            'branding_removed' => Workspace::owner($link->user)->plan()->feature('branding_removed'),
            // Footer per plan (Free full · Pro/Max one line · Enterprise none).
            ...PublicFooter::fields($link->user),
            // Who may decide, and whether the person looking can.
            'approver' => ApproverGate::viewer($request, $link),
            // "No answer means yes": offered by the owner, agreed by the approver.
            // Theirs and the owner's to know, not every visitor's.
            'silent_yes' => SilentYes::for($link, ApproverGate::sessionUser(request())),
            // Ideas to say yes or no to before they are designed; signed in only (a draft is not public).
            'ideas' => ($label = Ideas::label($link)) !== null && ($viewer = ApproverGate::sessionUser($request)) !== null
                && (ApproverGate::matches($viewer, $link) || Workspace::memberIds($link->user)->contains($viewer->id))
                ? Ideas::on($label)->map(Ideas::forClient(...))->all() : [],
            // Content Plan: the scope (null on a fixed-list link), the
            // channels to filter by, the filters applied, and per-state counts.
            'kind' => $link->isScoped() ? 'plan' : 'list',
            'scope' => PlanScope::toArray($link),
            'channels' => PlanScope::channels($link),
            'filters' => [
                'channel' => $filters['channel'] ?? null,
                'from' => $filters['from'] ?? null,
                'to' => $filters['to'] ?? null,
            ],
            'counts' => $counts,
            // v7 (UX review E2/E3): how far the client is, and whether all is reviewed.
            'summary' => self::summary($counts),
            // The views the owner lets the client switch between (grid, calendar, feed).
            'views' => $link->clientViews(),
            'window_days' => PlanQuota::scheduleWindowDays($link->user),
            'posts' => $posts->map(fn (SocialPost $p) => $this->postArray($p))->all(),
            // v7: Blog posts that need the client's approval (press releases).
            'documents' => $documents
                ->map(fn (BlogPost $d) => [
                    'id' => $d->ulid,
                    'type' => 'blog_post',
                    'title' => $d->title,
                    'cover_url' => $d->cover_file_id === null ? null : File::query()->find($d->cover_file_id)?->url(),
                    'blocks' => $d->publicBlocks(),
                    // waiting | changes_requested | approved | published
                    'state' => $d->status === 'published' ? 'approved' : $d->status,
                    'approval_by' => $d->approval_by,
                    'approval_at' => $d->approval_at?->toIso8601String(),
                    'comment' => $d->approval_comment,
                ])->all(),
        ]]);
    }

    /**
     * Approve, or ask for changes (with the reason as a comment). An
     * approval sends the post to the provider; a reason is required to
     * ask for changes — an empty one leaves the editor nothing to act on.
     */
    public function decide(Request $request, string $token, string $post, SocialPostRelay $relay): JsonResponse
    {
        $link = $this->resolve($token);
        if ($link instanceof JsonResponse) {
            return $link;
        }

        $approver = ApproverGate::authorize($request, $link);

        $validated = $request->validate([
            // Display only now; the signed-in approver is the identity.
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'decision' => ['required', 'in:approve,revise'],
            // The version their page showed: a yes is for that one.
            'version' => ['sometimes', 'nullable', 'string', 'max:64'],
            // Pointing at the picture says it too.
            'reason' => [...($request->filled('points') ? [] : ['required_if:decision,revise']), 'nullable', 'string', 'max:5000'],
            ...CommentPoints::rules(),
            // v7 (UX review E4): "Approve with note" — optional, only with approve.
            'note' => ['sometimes', 'nullable', 'string', 'max:5000', 'prohibited_unless:decision,approve'],
        ]);

        return $this->decideAs($request, $link, $post, $approver, $validated, $relay, 'web');
    }

    /**
     * THE decision path — /a (signed-in session) and MCP decide_approval
     * both end here, so the rules are one: in scope, still decidable, the
     * Free window, bind-on-first-use, idempotent repeats, one audit row.
     * The caller has already checked who the approver is.
     *
     * @param  array{decision: string, version?: string|null, reason?: string|null, note?: string|null, name?: string|null, points?: array<int, array<string, mixed>>|null}  $validated
     * @param  'web'|'mcp'  $source
     */
    public function decideAs(Request $request, SocialApprovalLink $link, string $post, User $approver, array $validated, SocialPostRelay $relay, string $source): JsonResponse
    {
        $this->link = $link;
        $name = self::displayName($validated['name'] ?? null, $approver);

        $socialPost = PlanScope::posts($link)->where('ulid', $post)->firstOrFail();

        $points = $validated['decision'] === 'revise' ? CommentPoints::clean($validated['points'] ?? null, $socialPost) : null;
        if ($validated['decision'] === 'revise') {
            $validated['reason'] = CommentPoints::body($validated['reason'] ?? null, $points, $socialPost);
            if ($validated['reason'] === '') {
                throw ValidationException::withMessages(['reason' => 'Say what should change.']);
            }
        }

        // The same decision again (a retry, a beacon after the fetch, a
        // double tap) is answered with where the post stands, not refused.
        if ($this->sameDecision($socialPost, $validated, $points, $approver)) {
            return $this->current($socialPost);
        }

        if (! self::open($socialPost, $link)) {
            return response()->json(['message' => 'This post has already been decided.'], 422);
        }

        // Free: only posts inside the scheduling window can be decided yet.
        $window = PlanScope::decidability($link, $socialPost);
        if (! $window['decidable'] && ! SharePlan::mayAnswer($link, $socialPost)) {
            return response()->json(['message' => 'Somebody else approves this post.', 'reason' => 'other_approver'], 422);
        }
        if (! $window['decidable']) {
            return response()->json([
                'message' => 'This post can be decided closer to its date.',
                'reason' => 'outside_window',
                'decidable_from' => $window['decidable_from'],
            ], 422);
        }

        // No time on the post: a yes would publish it at once (the relay
        // sends a post without a slot now). Refused; the sender sets a time.
        if ($validated['decision'] === 'approve' && $socialPost->scheduled_at === null) {
            return response()->json([
                'message' => self::NEEDS_TIME,
                'reason' => 'needs_time',
            ], 422);
        }

        ApproverGate::bindIfUnbound($request, $link, $approver,
            $validated['decision'] === 'approve' ? SocialApprovalDecision::APPROVED : SocialApprovalDecision::CHANGES_REQUESTED);

        if ($validated['decision'] === 'approve') {
            $version = $socialPost->fingerprint();
            if (($validated['version'] ?? $version) !== $version) {
                return $this->changed($socialPost);
            }
            // Two approvers: the first yes is kept, the post waits for the other one.
            $first = TwoYes::take($socialPost, $link, $approver, $name);
            if ($first !== null) {
                $note = trim((string) ($validated['note'] ?? ''));
                if ($note !== '') {
                    SocialPostComment::create(['social_post_id' => $socialPost->id, 'author_name' => $name, 'role' => 'APPROVER', 'body' => $note]);
                }
                ApproverGate::record($request, $link, $socialPost, SocialApprovalDecision::APPROVED, $approver, $name, $source, $note !== '' ? $note : null);

                return $this->current($socialPost);
            }
            $own = $name;
            $name = self::bothNames($socialPost, $name);
            $was = $socialPost->approval;
            $outcome = $this->approveFor($link, $socialPost, $name, $relay, $approver, $version);
            if ($outcome === false) {
                $socialPost->refresh();
                if ($socialPost->approval === $was && $socialPost->fingerprint() !== $version) {
                    return $this->changed($socialPost);
                }

                // Someone else's request won the race: the same yes is fine.
                return $this->sameDecision($socialPost->refresh(), $validated)
                    ? $this->current($socialPost)
                    : response()->json(['message' => 'This post has already been decided.'], 422);
            }
            if (is_string($outcome)) {
                return response()->json(['message' => $outcome], 422);
            }
            $note = trim((string) ($validated['note'] ?? ''));
            if ($note !== '') {
                SocialPostComment::create([
                    'social_post_id' => $socialPost->id,
                    'author_name' => $own,
                    'role' => 'APPROVER',
                    'body' => $note,
                ]);
            }
            ApproverGate::record($request, $link, $socialPost, SocialApprovalDecision::APPROVED, $approver, $own, $source, $note !== '' ? $note : null);
            // A post held for its slot already told the owner (HELD).
            if (! SocialPostRelay::heldForLater($socialPost->refresh())) {
                $link->user->notify(new SocialPostDecided($link, SocialPostDecided::APPROVED, $name, 1, $socialPost));
            }
            ProductEvents::approvalDecision($link, $socialPost, 'approved');
        } else {
            $taken = SocialPostRelay::whileNotSending($socialPost, fn (): bool => self::open($socialPost, $link) && $socialPost->update([
                'approval' => SocialPostApproval::Revision,
                'approval_by' => $name,
                'approval_at' => now(),
            ]));
            if (! $taken) {
                return response()->json(['message' => 'This post was approved a moment ago. Reload the page to see where it stands.'], 422);
            }
            SocialPostComment::create([
                'social_post_id' => $socialPost->id,
                'author_name' => $name,
                'role' => 'APPROVER',
                'body' => $validated['reason'],
                'points' => $points,
            ]);
            ApproverGate::record($request, $link, $socialPost, SocialApprovalDecision::CHANGES_REQUESTED, $approver, $name, $source, $validated['reason']);
            $link->user->notify(new SocialPostDecided(
                $link, SocialPostDecided::REVISE, $name, 1, $socialPost,
                str($validated['reason'])->limit(200)->toString(),
            ));
            ProductEvents::approvalDecision($link, $socialPost, 'changes_requested');
        }

        return $this->current($socialPost);
    }

    /**
     * Is this the decision the post already carries? Approve: it was
     * approved (and may have gone out since). Changes: it is waiting for
     * changes and the client's latest word on it is this same reason.
     *
     * @param  array<string, mixed>  $validated
     * @param  list<array{slide: int, x: float, y: float, text: string, file: string|null}>|null  $points
     */
    private function sameDecision(SocialPost $post, array $validated, ?array $points = null, ?User $approver = null): bool
    {
        if ($validated['decision'] === 'approve') {
            return $post->approval === SocialPostApproval::Approved || ($post->held() && TwoYes::gave($post, $approver));
        }

        if ($post->approval !== SocialPostApproval::Revision) {
            return false;
        }

        $last = $post->comments()->whereNull('parent_id')->where('role', 'APPROVER')->latest('id')->first();

        return $last !== null && trim((string) $last->body) === trim((string) ($validated['reason'] ?? ''))
            && CommentPoints::samePlaces($last->points, $points);
    }

    /** Still waiting for an answer on this link? */
    private static function open(SocialPost $post, SocialApprovalLink $link): bool
    {
        return $post->status === SocialPostStatus::Scheduled && in_array($post->approval, PlanScope::decidableFrom($link), true);
    }

    /** Edited since their page loaded: shown to them again, nothing approved. */
    private function changed(SocialPost $post): JsonResponse
    {
        return response()->json(['message' => self::CHANGED, 'code' => 'post_changed', 'post' => $this->postArray($post->fresh(['targets.account', 'comments.replies']))], 409);
    }

    private const CHANGED = 'This post changed while you were looking at it. Check it again, then approve.';

    private function current(SocialPost $post): JsonResponse
    {
        return response()->json(['data' => $this->postArray($post->fresh(['targets.account', 'comments.replies']))]);
    }

    /**
     * Approve all — the client's group approval (RF-043). One request for
     * the posts the client was looking at: `post_ids` is what their page
     * showed, so a post the editor added a minute ago is not approved
     * unseen.
     *
     * Not all-or-nothing, and it cannot be: each approval hands a post to
     * the provider, which no transaction can take back. What can be decided
     * up front is: the Credits for the whole batch are checked before any
     * post leaves, and a provider failure on one post is reported on that
     * post while the rest go through.
     *
     * Sent in place while the request is young; past SYNC_BUDGET seconds the
     * rest are approved and handed to SendApprovedHeldPosts, so a long plan
     * is never cut off halfway by the web server's timeout (bug 14 Nov: 22
     * posts, only the first 11 approved).
     */
    public function approveAll(Request $request, string $token, SocialPostRelay $relay): JsonResponse
    {
        $link = $this->resolve($token);
        if ($link instanceof JsonResponse) {
            return $link;
        }

        $approver = ApproverGate::authorize($request, $link);

        $validated = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'post_ids' => ['required', 'array', 'min:1', 'max:50'],
            'post_ids.*' => ['string'],
            // { <post id>: the version their page showed }
            'versions' => ['sometimes', 'array', 'max:50'],
            'versions.*' => ['string', 'max:64'],
        ]);
        $name = self::displayName($validated['name'] ?? null, $approver);

        $eligible = PlanScope::posts($link)
            ->whereIn('ulid', array_unique($validated['post_ids']))
            ->where('status', SocialPostStatus::Scheduled)
            ->whereIn('approval', array_map(fn (SocialPostApproval $a) => $a->value, PlanScope::decidableFrom($link)))
            ->orderBy('scheduled_at')
            ->get()
            // Free: only what is inside the scheduling window yet.
            ->filter(fn (SocialPost $p) => PlanScope::decidability($link, $p)['decidable'] && ! TwoYes::gave($p, $approver))
            ->values();

        if ($eligible->isEmpty()) {
            // Approve-all again, once everything it named is approved: the
            // same answer as the first time, nothing sent twice.
            $named = PlanScope::posts($link)->whereIn('ulid', array_unique($validated['post_ids']))->get();
            if ($named->isNotEmpty() && $named->every(fn (SocialPost $p) => $p->approval === SocialPostApproval::Approved || TwoYes::gave($p, $approver))) {
                $posts = PlanScope::posts($link)->with(['targets.account', 'comments.replies'])->orderBy('scheduled_at')->get();

                return response()->json(['data' => [
                    'posts' => $posts->map(fn (SocialPost $p) => $this->postArray($p))->all(),
                    'results' => $named->map(fn (SocialPost $p) => ['id' => $p->ulid, 'approved' => true, 'message' => null])->values()->all(),
                ]]);
            }

            return response()->json(['message' => 'These posts have already been decided.'], 422);
        }

        $need = SocialPostRelay::need($link->user, $eligible->reject(fn (SocialPost $p) => TwoYes::firstOfTwo($p, $link, $approver))->values());
        $balance = Credits::balance($link->user);
        if ($balance < $need) {
            $link->user->notify(new SocialPostDecided(
                $link, SocialPostDecided::BLOCKED, $name, $eligible->count(), null,
                "Approving these needs {$need} Credits and the balance has {$balance} — top up, then send them from Approval links.",
            ));

            return response()->json(['message' => $this->blockedMessage($link)], 422);
        }

        ApproverGate::bindIfUnbound($request, $link, $approver, SocialApprovalDecision::APPROVED);

        $results = [];
        $approved = 0;
        $shown = $name;
        $deferred = false;
        $started = microtime(true);
        foreach ($eligible as $post) {
            $defer = microtime(true) - $started >= self::$syncBudget;
            $version = $post->fingerprint();
            if (($validated['versions'][$post->ulid] ?? $version) !== $version) {
                $results[] = ['id' => $post->ulid, 'approved' => false, 'message' => self::CHANGED];

                continue;
            }
            if ($post->scheduled_at !== null && TwoYes::take($post, $link, $approver, $shown) !== null) {
                ApproverGate::record($request, $link, $post, SocialApprovalDecision::APPROVED, $approver, $shown);
                $results[] = ['id' => $post->ulid, 'approved' => true, 'message' => null];

                continue;
            }
            $name = self::bothNames($post, $shown);
            $outcome = $this->approveFor($link, $post, $name, $relay, $approver, $version, $defer);
            $deferred = $deferred || ($defer && $outcome === true);
            $results[] = [
                'id' => $post->ulid,
                'approved' => $outcome === true,
                'message' => is_string($outcome) ? $outcome : null,
            ];
            $approved += $outcome === true ? 1 : 0;
            if ($outcome === true) {
                ApproverGate::record($request, $link, $post, SocialApprovalDecision::APPROVED, $approver, $shown);
                ProductEvents::approvalDecision($link, $post, 'approved');
            }
        }

        if ($deferred) {
            SendApprovedHeldPosts::dispatch();
        }

        if ($approved > 0) {
            $link->user->notify(new SocialPostDecided(
                $link, SocialPostDecided::APPROVED, $name, $approved,
                $approved === 1 ? $eligible->first(fn ($p) => $p->approval === SocialPostApproval::Approved) : null,
            ));
        }

        $posts = PlanScope::posts($link)->with(['targets.account', 'comments.replies'])->orderBy('scheduled_at')->get();

        return response()->json(['data' => [
            'posts' => $posts->map(fn (SocialPost $p) => $this->postArray($p))->all(),
            'results' => $results,
        ]]);
    }

    /**
     * A client's yes, through the one approve path. True when it went,
     * false when someone decided first, or the sentence the client may
     * read when it could not go — the real reason (a short balance, a
     * provider refusal) goes to the owner, never to the client: their page
     * is not where the editor's Credits are discussed.
     */
    private function approveFor(SocialApprovalLink $link, SocialPost $post, string $name, SocialPostRelay $relay, User $approver, string $version, bool $defer = false): bool|string
    {
        // Approve-all included: a post with no time is never sent by a yes.
        if ($post->scheduled_at === null) {
            return self::NEEDS_TIME;
        }

        try {
            // Asked again with the post locked: the other approver may have said
            // no, or the owner saved an edit, while this yes was on its way.
            $approved = $relay->approve($post, $name, PlanScope::decidableFrom($link), holdBeyondHorizon: true, deferSend: $defer,
                still: fn (SocialPost $p): bool => $p->unsetRelation('targets')->fingerprint() === $version && TwoYes::completes($p, $link, $approver));

            // A slot further out than the relay takes: the yes stands and
            // the post goes out by itself once it is close enough. The
            // owner is told; the client's tap is never a dead end.
            // A batch's deferred send is not "held": the job sends it in minutes.
            if ($approved && SocialPostRelay::heldForLater($post->refresh())
                && (! $defer || ScheduleHorizon::beyond($post->provider, $post->scheduled_at))) {
                $link->user->notify(new SocialPostDecided($link, SocialPostDecided::HELD, $name, 1, $post, self::heldReason($post)));
            }

            return $approved;
        } catch (ValidationException|AccountReconnectRequired|PublishPreflightFailed|NotEnoughCredits|ScheduleBeyondHorizon $e) {
            $why = $e->getMessage();
        } catch (Throwable $e) {
            report($e);
            $why = self::refusedBy($post, $e).' Try sending it again from Approval links.';
        }

        $link->user->notify(new SocialPostDecided($link, SocialPostDecided::BLOCKED, $name, 1, $post, $why));

        return $this->blockedMessage($link);
    }

    /** What the owner reads about a post approved but waiting for its slot. */
    public static function heldReason(SocialPost $post): string
    {
        $days = ScheduleHorizon::days($post->provider);
        $from = $days === null ? null : $post->scheduled_at?->copy()->subDays($days);

        return 'It is scheduled for '.$post->scheduled_at?->format('j M Y, H:i').' UTC, further ahead than the networks accept'
            .($days !== null ? " (at most {$days} days)" : '')
            .'. It stays approved and is sent automatically'
            .($from !== null ? ' from '.$from->format('j M Y') : ' once it is close enough')
            .'. Nothing else to do.';
    }

    /** "{Network} did not accept it: {reason}" — never the relay's name. */
    public static function refusedBy(SocialPost $post, Throwable $e): string
    {
        $networks = $post->targets()->with('account')->get()
            ->map(fn ($t) => $t->account?->platform?->value)->filter()->unique()
            ->map(fn ($n) => PublishFailure::networkName($n))->values();
        $network = $networks->isEmpty() ? 'The network' : $networks->join(', ', ' and ');

        $raw = $e instanceof RequestException
            ? ($e->response->json('message') ?? $e->response->json('error.message') ?? $e->response->json('error') ?? $e->response->body())
            : $e->getMessage();
        $raw = is_string($raw) ? $raw : (string) json_encode($raw);
        if (PublishFailure::isTikTokFormat($raw)) {
            return PublishFailure::reason('media_spec', 'tiktok', $raw);
        }
        $reason = PublishFailure::detail($raw) ?? 'no reason given';

        return "{$network} did not accept it: {$reason}.";
    }

    private function blockedMessage(SocialApprovalLink $link): string
    {
        return "This can’t go out right now — {$link->user->name} has been told.";
    }

    /**
     * Take a decision back — Undo while fresh, Take it back later; the
     * server does not tell the two apart. An approved post is pulled from
     * the provider (its Credits come back) and waits again. Only while it
     * has not gone out: history cannot be undecided. The retraction is
     * written as a comment, never by erasing the old line.
     */
    public function retract(Request $request, string $token, string $post, SocialPostRelay $relay): JsonResponse
    {
        $link = $this->resolve($token);
        if ($link instanceof JsonResponse) {
            return $link;
        }

        $approver = ApproverGate::authorize($request, $link);

        $validated = $request->validate(['name' => ['sometimes', 'nullable', 'string', 'max:120']]);
        $name = self::displayName($validated['name'] ?? null, $approver);
        $socialPost = PlanScope::posts($link)->where('ulid', $post)->firstOrFail();

        return SocialPostRelay::whileNotSending($socialPost, function () use ($request, $link, $socialPost, $approver, $name, $relay): JsonResponse {
            $was = $socialPost->approval;

            // Two approvers: only their own first yes to take back; nothing went anywhere yet.
            if ($socialPost->status === SocialPostStatus::Scheduled && $socialPost->held() && TwoYes::gave($socialPost, $approver)) {
                TwoYes::forget($socialPost);
                SocialPostComment::create(['social_post_id' => $socialPost->id, 'author_name' => $name, 'role' => 'APPROVER', 'body' => 'Approval taken back.']);
                ApproverGate::record($request, $link, $socialPost, SocialApprovalDecision::RETRACTED, $approver, $name);

                return $this->current($socialPost);
            }

            if ($socialPost->status !== SocialPostStatus::Scheduled
                || ! in_array($was, [SocialPostApproval::Approved, SocialPostApproval::Revision], true)) {
                return response()->json(['message' => 'This post has already gone out — it cannot be taken back.'], 422);
            }

            if ($was === SocialPostApproval::Approved) {
                $relay->recall($socialPost, 'Approval taken back');
            }

            $socialPost->update(['approval' => SocialPostApproval::Client, 'approval_by' => null, 'approval_at' => null]);
            SocialPostComment::create([
                'social_post_id' => $socialPost->id,
                'author_name' => $name,
                'role' => 'APPROVER',
                'body' => $was === SocialPostApproval::Approved ? 'Approval taken back.' : 'Request for changes taken back.',
            ]);
            ApproverGate::record($request, $link, $socialPost, SocialApprovalDecision::RETRACTED, $approver, $name);
            ProductEvents::approvalDecision($link, $socialPost, 'retracted');

            return response()->json(['data' => $this->postArray($socialPost->fresh(['targets.account', 'comments.replies']))]);
        });
    }

    /**
     * A comment, a reply, or a caption suggestion from the client.
     */
    public function comment(Request $request, string $token, string $post): JsonResponse
    {
        $link = $this->resolve($token);
        if ($link instanceof JsonResponse) {
            return $link;
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'body' => ['required', 'string', 'max:5000'],
            'parent_id' => ['sometimes', 'nullable', 'string'],
            'suggestion' => ['sometimes', 'nullable', 'string', 'max:63206'],
        ]);

        $socialPost = PlanScope::posts($link)->where('ulid', $post)->firstOrFail();
        $parent = isset($validated['parent_id'])
            ? $socialPost->comments()->where('ulid', $validated['parent_id'])->firstOrFail()
            : null;

        $comment = SocialPostComment::create([
            'social_post_id' => $socialPost->id,
            'parent_id' => $parent?->id,
            'author_name' => $validated['name'],
            'role' => 'COMMENTER',
            'body' => $validated['body'],
            'suggestion' => $parent ? null : ($validated['suggestion'] ?? null),
        ]);
        // Somebody said something about it: silence no longer counts for this post.
        SocialPost::query()->whereKey($socialPost->id)->update(['told' => null]);

        return response()->json(['data' => $comment->toPublicArray()], 201);
    }

    /** Yes or no to one idea; "asked" takes the answer back. */
    public function idea(Request $request, string $token, string $post): JsonResponse
    {
        $link = $this->resolve($token);
        if ($link instanceof JsonResponse) {
            return $link;
        }
        $approver = ApproverGate::authorize($request, $link);
        $validated = $request->validate([
            'answer' => ['required', 'in:'.implode(',', [Ideas::YES, Ideas::NO, Ideas::ASKED])],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        $label = Ideas::label($link);
        $draft = $label === null ? null : Ideas::on($label)->firstWhere('ulid', $post);
        abort_if($draft === null, 404);
        // The same answer again (a retry) changes nothing and tells nobody.
        if ($draft->idea['state'] !== $validated['answer'] || trim((string) ($validated['note'] ?? '')) !== (string) ($draft->idea['note'] ?? '')) {
            Ideas::answer($draft, $link, $approver, $validated['answer'], $validated['note'] ?? null);
        }

        return response()->json(['data' => Ideas::forClient($draft)]);
    }

    /** "No answer means yes": the approver agrees, or stops it (SilentYes). */
    public function silentYes(Request $request, string $token): JsonResponse
    {
        $link = $this->resolve($token);
        if ($link instanceof JsonResponse) {
            return $link;
        }
        $approver = ApproverGate::authorize($request, $link);
        $agree = $request->validate(['agree' => ['required', 'boolean']])['agree'];
        if ($agree && ! SilentYes::offered($link)) {
            return response()->json(['message' => 'This is not offered on this plan.', 'reason' => 'not_offered'], 422);
        }
        if ((bool) $agree !== SilentYes::agreed($link)) {
            $link->forceFill([
                'silent_yes_at' => $agree ? now() : null,
                'silent_yes_by' => $agree ? mb_strtolower(trim($approver->email)) : null,
            ])->save();
        }

        return response()->json(['data' => SilentYes::toArray($link)]);
    }

    /**
     * Sign in by email: a one-time link (15 minutes, single use) that signs
     * in — or creates — the account for that address and returns to the
     * approval page. Sent only when the address is the link's approver
     * (any address on an old, still unbound link). Always 202 with the same
     * words, so the endpoint never says whether an address matched.
     */
    public function emailLink(Request $request, string $token): JsonResponse
    {
        $link = $this->resolve($token);
        if ($link instanceof JsonResponse) {
            return $link;
        }

        $validated = $request->validate(['email' => ['required', 'string', 'email:rfc', 'max:254']]);
        $email = mb_strtolower(trim($validated['email']));

        ApproverSignIn::send($link, $email);

        return response()->json([
            'message' => 'If that address can approve this link, a sign-in link is on its way. It works once, for 15 minutes.',
        ], 202);
    }

    /** "Dewi and Budi" once both said yes. */
    private static function bothNames(SocialPost $post, string $name): string
    {
        $first = TwoYes::shown($post, null)['name'] ?? null;

        return $first === null ? $name : mb_substr("{$first} and {$name}", 0, 120);
    }

    /** What the approver typed, else their account name. */
    private static function displayName(?string $typed, User $approver): string
    {
        $typed = trim((string) $typed);

        return $typed !== '' ? $typed : ($approver->name ?: explode('@', $approver->email)[0]);
    }

    private function resolve(string $token): SocialApprovalLink|JsonResponse
    {
        $link = SocialApprovalLink::query()->where('token_hash', SocialApprovalLink::hashToken($token))->with('user')->first();

        // An owner whose account is being deleted is gone to the public.
        if ($link === null || $link->user === null || $link->user->status === UserStatus::PendingDeletion) {
            abort(404);
        }
        // A sample link (SampleData) opens for its owner only.
        if ($link->is_demo && ! Workspace::memberIds($link->user)->contains(auth()->id())) {
            abort(404);
        }
        if ($link->revoked_at !== null) {
            // The name, as on 410: the dead page tells the client whom to ask.
            // v7 (UX review E2): replaced = a newer link took its place.
            $replaced = $link->replaced_by_id !== null;

            return response()->json([
                'message' => $replaced ? 'This link was replaced by a newer one.' : 'This link was turned off.',
                'state' => $replaced ? 'replaced' : 'revoked',
                'editor' => $link->user->name,
                // The turned-off page: footer + the owner's public contact.
                ...PublicFooter::fields($link->user),
                'contact' => PublicFooter::contact($link->user),
            ], 409);
        }
        if ($link->expired()) {
            return response()->json(['message' => 'This link has expired.', 'state' => 'expired', 'editor' => $link->user->name, ...PublicFooter::fields($link->user), 'contact' => PublicFooter::contact($link->user)], 410);
        }

        $this->link = $link;

        return $link;
    }

    /**
     * What a client may see of a post: no ids beyond its own, no provider
     * fields, no workspace label.
     *
     * @return array<string, mixed>
     */
    private function postArray(SocialPost $post): array
    {
        $link = $this->link;
        $window = $link === null ? ['decidable' => false, 'decidable_from' => null] : PlanScope::decidability($link, $post);
        $tz = $link === null ? (string) config('app.timezone') : PlanScope::timezone($link);

        return [
            'id' => $post->ulid,
            'caption' => $post->caption,
            'media' => MediaLinks::freshMedia($post->media) ?? [],
            // View-agnostic (Grid / Calendar / Feed): every channel the post
            // goes to, media with kind and aspect, one state, and whether the
            // client may decide on it now.
            'channels' => $post->targets->map(fn ($t) => [
                'id' => $t->account->ulid,
                'platform' => $t->account->platform->value,
                'handle' => $t->account->username,
            ])->values()->all(),
            'media_items' => $this->media[$post->id] ?? (PlanScope::media(collect([$post]))[$post->id] ?? []),
            'state' => PlanScope::state($post),
            'decidable' => $window['decidable'],
            'decidable_from' => $window['decidable_from'],
            'local_date' => PlanScope::when($post)?->setTimezone($tz)->format('Y-m-d'),
            'scheduled_at' => $post->scheduled_at?->toIso8601String(),
            'approval' => $post->approval?->value,
            'version' => $post->fingerprint(),
            'approval_by' => $post->approval_by,
            'approval_at' => $post->approval_at?->toIso8601String(),
            // Two approvers: who said yes already; the post waits for the other one.
            'first_yes' => TwoYes::shown($post, ApproverGate::sessionUser(request())),
            'targets' => $post->targets->map(fn ($t) => [
                'platform' => $t->account->platform,
                'username' => $t->account->username,
                'caption' => $t->configuration['caption'] ?? null,
                // Who is tagged or invited, and where: part of what they say yes to.
                'instagram' => InstagramExtras::shown($t->account?->platform, $t->configuration, $post->media, $post->type === 'story'),
                // v7 (UX review E1): the text that goes out on this account,
                // and whether it differs from the post's caption.
                'caption_effective' => ($t->configuration['caption'] ?? null) ?: $post->caption,
                'custom_caption' => ($t->configuration['caption'] ?? null) !== null && ($t->configuration['caption'] ?? null) !== '' && $t->configuration['caption'] !== $post->caption,
            ])->all(),
            'captions_differ' => $post->targets->contains(fn ($t) => ($t->configuration['caption'] ?? null) !== null
                && ($t->configuration['caption'] ?? null) !== '' && $t->configuration['caption'] !== $post->caption),
            'comments' => $post->comments
                ->filter(fn (SocialPostComment $c) => $c->resolved_at === null)
                ->map(fn (SocialPostComment $c) => $c->setRelation('post', $post)->toPublicArray())->values()->all(),
        ];
    }

    /**
     * v7: the client decides on a Blog post on the link. Approve publishes
     * it to the Blog (with an optional note); request changes needs the
     * reason and sends it back to the owner as a draft-to-fix.
     */
    public function decideDocument(Request $request, string $token, string $document): JsonResponse
    {
        $link = $this->resolve($token);
        if ($link instanceof JsonResponse) {
            return $link;
        }
        $approver = ApproverGate::authorize($request, $link);
        $validated = $request->validate([
            'name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'decision' => ['required', 'in:approve,revise'],
            'reason' => ['required_if:decision,revise', 'nullable', 'string', 'max:5000'],
            'note' => ['sometimes', 'nullable', 'string', 'max:5000', 'prohibited_unless:decision,approve'],
        ]);
        $post = BlogPost::query()->where('social_approval_link_id', $link->id)->where('ulid', $document)->firstOrFail();
        if ($post->status !== 'waiting') {
            return response()->json(['message' => 'This post has already been decided.'], 422);
        }
        $name = self::displayName($validated['name'] ?? null, $approver);
        $state = $validated['decision'] === 'approve' ? 'approved' : 'changes_requested';
        if ($validated['decision'] === 'approve') {
            $post->update([
                'status' => 'published',
                'published_at' => now(),
                'approval_by' => $name,
                'approval_at' => now(),
                'approval_comment' => trim((string) ($validated['note'] ?? '')) ?: null,
            ]);
        } else {
            $post->update([
                'status' => 'changes_requested',
                'approval_by' => $name,
                'approval_at' => now(),
                'approval_comment' => $validated['reason'],
            ]);
        }

        return response()->json(['data' => ['id' => $post->ulid, 'state' => $state]]);
    }

    /**
     * The client's progress on a link: reviewed = approved (incl. scheduled /
     * published since) + changes requested; all_reviewed when nothing waits.
     *
     * @param  array<string, int>  $counts  PlanScope::counts()
     * @return array{total: int, reviewed: int, approved: int, changes_requested: int, waiting: int, all_reviewed: bool}
     */
    public static function summary(array $counts): array
    {
        $approved = ($counts[PlanScope::STATE_APPROVED] ?? 0) + ($counts[PlanScope::STATE_SCHEDULED] ?? 0) + ($counts[PlanScope::STATE_PUBLISHED] ?? 0);
        $changes = $counts[PlanScope::STATE_CHANGES] ?? 0;
        $waiting = $counts[PlanScope::STATE_WAITING] ?? 0;

        return [
            'total' => $counts['total'] ?? 0,
            'reviewed' => $approved + $changes,
            'approved' => $approved,
            'changes_requested' => $changes,
            'waiting' => $waiting,
            'all_reviewed' => ($counts['total'] ?? 0) > 0 && $waiting === 0,
        ];
    }
}
