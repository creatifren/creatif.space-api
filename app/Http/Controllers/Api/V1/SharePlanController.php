<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\ClientLabel;
use App\Models\Handle;
use App\Models\SocialAccount;
use App\Models\SocialApprovalLink;
use App\Models\User;
use App\Support\ApproverGate;
use App\Support\ApproverSignIn;
use App\Support\MorningSummary;
use App\Support\PublicFooter;
use App\Support\SharePlan;
use App\Support\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Share plan (prototype v1.32): one fixed link per label or account.
 *
 * Owner: GET / PATCH /client-labels/{label}/share and
 * /social-accounts/{account}/share (slug, Ask for approval, answer hours),
 * GET /shared-plans (More › Shared plans).
 *
 * Client: GET /share/{handle}/{slug} — only the approver (or the owner's
 * workspace) after signing in; then the same page data as /a/{token}, plus
 * the token so the page decides through the existing /a/{token}/… routes.
 */
class SharePlanController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $owner = Workspace::owner($request->user());
        $links = SocialApprovalLink::query()
            ->where('user_id', $owner->id)
            ->whereIn('kind', [SocialApprovalLink::KIND_LABEL, SocialApprovalLink::KIND_ACCOUNT])
            ->whereNull('revoked_at')
            ->with(['user.handle', 'clientLabel'])
            ->orderBy('title')
            ->limit(200)
            ->get();

        return response()->json(['data' => $links->map(fn (SocialApprovalLink $l) => [...SharePlan::toArray($l), 'next_waiting' => MorningSummary::nextWaiting($l)])->values()->all()]);
    }

    public function showLabel(Request $request, ClientLabel $clientLabel): JsonResponse
    {
        Gate::allowIf(fn ($user) => $clientLabel->user_id === Workspace::owner($user)->id);

        return response()->json(['data' => SharePlan::toArray(SharePlan::linkFor($clientLabel))]);
    }

    public function updateLabel(Request $request, ClientLabel $clientLabel): JsonResponse
    {
        Gate::allowIf(fn ($user) => $clientLabel->user_id === Workspace::owner($user)->id && Workspace::canWrite($user));

        return $this->applyUpdate($request, $clientLabel);
    }

    public function showAccount(Request $request, SocialAccount $socialAccount): JsonResponse
    {
        Gate::allowIf(fn ($user) => $socialAccount->user_id === Workspace::owner($user)->id);

        return response()->json(['data' => SharePlan::toArray(SharePlan::linkFor($socialAccount))]);
    }

    public function updateAccount(Request $request, SocialAccount $socialAccount): JsonResponse
    {
        Gate::allowIf(fn ($user) => $socialAccount->user_id === Workspace::owner($user)->id && Workspace::canWrite($user));

        return $this->applyUpdate($request, $socialAccount);
    }

    private function applyUpdate(Request $request, ClientLabel|SocialAccount $target): JsonResponse
    {
        $validated = $request->validate([
            'slug' => ['sometimes', 'string', 'min:3', 'max:30', 'regex:'.SharePlan::SLUG_RULE],
            'ask_for_approval' => ['sometimes', 'boolean'],
            // How long before its time a post must be approved (1 hour – 7 days).
            'answer_hours' => ['sometimes', 'integer', Rule::in([1, 2, 6, 12, 24, 48, 72, 168])],
        ]);

        $link = SharePlan::linkFor($target);
        $slugField = $target instanceof ClientLabel ? 'slug' : 'share_slug';

        if (isset($validated['slug'])) {
            $slug = mb_strtolower($validated['slug']);
            if ($slug !== $target->getAttribute($slugField) && SharePlan::taken((int) $target->user_id, $slug, $target)) {
                return response()->json([
                    'message' => 'That address is already used by another plan or page — try another.',
                    'errors' => ['slug' => ['Already in use.']],
                ], 422);
            }
            $target->forceFill([$slugField => $slug]);
        }
        if (array_key_exists('ask_for_approval', $validated)) {
            $target->forceFill(['share_ask' => (bool) $validated['ask_for_approval']]);
        }
        $target->save();

        if (isset($validated['answer_hours'])) {
            $link->forceFill(['answer_hours' => (int) $validated['answer_hours']])->save();
        }
        SharePlan::sync($target, approver: false);

        return response()->json(['data' => SharePlan::toArray($link->refresh())]);
    }

    /**
     * creatif.space/{handle}/{slug}. Sign-in first: 401 sign_in_required,
     * 403 approver_mismatch (with a hint of the right address), 404 unknown,
     * 409 turned off.
     */
    /**
     * The Share plan link at creatif.space/{handle}/{slug}, or 404.
     *
     * @return array{0: User, 1: SocialApprovalLink}
     */
    private function resolveShare(string $handle, string $slug): array
    {
        $record = Handle::query()->where('name', Handle::normalize($handle))->whereNotNull('user_id')->with('user')->first();
        $owner = $record?->user;
        abort_if($owner === null || $owner->status !== UserStatus::Active, 404);

        $link = SocialApprovalLink::query()
            ->where('user_id', $owner->id)
            ->where('slug', mb_strtolower($slug))
            ->whereIn('kind', [SocialApprovalLink::KIND_LABEL, SocialApprovalLink::KIND_ACCOUNT])
            ->latest('id')
            ->first();
        abort_if($link === null, 404);

        return [$owner, $link];
    }

    /**
     * G37: the client signs in by email on the Share plan page (no token in
     * hand before signing in). Same one-time link as /a/{token}/email-link,
     * and the link brings them back to creatif.space/{handle}/{slug}.
     * Always 202: it never says whether the address matched.
     */
    public function emailLink(Request $request, string $handle, string $slug): JsonResponse
    {
        [, $link] = $this->resolveShare($handle, $slug);
        $validated = $request->validate(['email' => ['required', 'string', 'email:rfc', 'max:254']]);

        if ($link->revoked_at === null) {
            ApproverSignIn::send($link, mb_strtolower(trim($validated['email'])));
        }

        return response()->json([
            'message' => 'If that address can see this plan, a sign-in link is on its way. It works once, for 15 minutes.',
        ], 202);
    }

    public function show(Request $request, string $handle, string $slug): JsonResponse
    {
        [$owner, $link] = $this->resolveShare($handle, $slug);

        if ($link->revoked_at !== null) {
            return response()->json([
                'message' => 'This link is no longer active.',
                'state' => 'revoked',
                'editor' => $owner->name,
                ...PublicFooter::fields($owner),
                'contact' => PublicFooter::contact($owner),
            ], 409);
        }

        $viewer = ApproverGate::sessionUser($request);
        if ($viewer === null) {
            return response()->json([
                'message' => 'Sign in to see this plan.',
                'reason' => 'sign_in_required',
                'methods' => ApproverGate::METHODS,
                'editor' => $owner->name,
                'approver_hint' => $link->approver_email === null ? null : ApproverGate::hint($link->approver_email),
            ], 401);
        }

        $member = Workspace::memberIds($owner)->contains($viewer->id);
        if (! $member && ! ApproverGate::matches($viewer, $link)) {
            return response()->json([
                'message' => $link->approver_email === null
                    ? 'This plan has no approver yet. Ask '.$owner->name.' to add you.'
                    : 'This plan was shared with a different email address. Sign in with that address to see it.',
                'reason' => 'approver_mismatch',
                'expected_hint' => $link->approver_email === null ? null : ApproverGate::hint($link->approver_email),
                'editor' => $owner->name,
            ], 403);
        }

        $page = app(PublicApprovalController::class)->show($request, (string) $link->token);
        $payload = $page->getData(true);
        $payload['data'] = [
            ...($payload['data'] ?? []),
            'kind' => 'share',
            // The page decides through /a/{token}/… with this.
            'token' => $link->token,
            'share' => [
                'kind' => $link->kind,
                'slug' => $link->slug,
                'ask_for_approval' => SharePlan::asks($link),
                'answer_hours' => $link->answerHours(),
                'viewer_is_owner' => $member,
            ],
        ];

        return response()->json($payload, $page->getStatusCode());
    }
}
