<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\SocialPostStatus;
use App\Http\Controllers\Controller;
use App\Models\ClientLabel;
use App\Models\SocialPost;
use App\Support\Ideas;
use App\Support\SharePlan;
use App\Support\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** POST /client-labels/{label}/ideas: ask this client about the words of some drafts first, or stop asking (App\Support\Ideas). */
class IdeasController extends Controller
{
    public function store(Request $request, ClientLabel $clientLabel): JsonResponse
    {
        Gate::allowIf(fn ($user) => $clientLabel->user_id === Workspace::owner($user)->id && Workspace::canWrite($user));
        $validated = $request->validate([
            'post_ids' => ['required', 'array', 'min:1', 'max:'.Ideas::MAX],
            'post_ids.*' => ['string', 'max:26', 'distinct'],
            'ask' => ['sometimes', 'boolean'],
        ]);
        $ask = $validated['ask'] ?? true;
        if ($ask && ($clientLabel->approver_email === null || ! SharePlan::labelAsks($clientLabel))) {
            return response()->json(['message' => "{$clientLabel->name} has nobody who approves. Add the approver’s email, and turn on Ask for approval.", 'reason' => 'no_approver'], 422);
        }

        $accounts = $clientLabel->accounts()->pluck('social_accounts.id');
        $drafts = SocialPost::query()->real()
            ->where('user_id', $clientLabel->user_id)
            ->where('status', SocialPostStatus::Draft)
            ->whereIn('ulid', $validated['post_ids'])
            ->whereHas('targets', fn ($q) => $q->whereIn('social_account_id', $accounts))
            ->get();
        if ($drafts->count() !== count($validated['post_ids'])) {
            return response()->json(['message' => "Some of these are not drafts on {$clientLabel->name}’s accounts any more. Nothing was sent.", 'reason' => 'not_theirs'], 422);
        }
        if ($ask && $drafts->contains(fn (SocialPost $p) => trim((string) $p->caption) === '')) {
            return response()->json(['message' => 'Write the idea first: a draft without words says nothing to your client.', 'reason' => 'no_words'], 422);
        }

        $ask ? Ideas::ask($drafts, $clientLabel) : $drafts->each(fn (SocialPost $p) => $p->forceFill(['idea' => null])->saveQuietly());

        return response()->json(['data' => [
            'url' => SharePlan::url(SharePlan::linkFor($clientLabel)->loadMissing('user.handle')),
            'posts' => $drafts->map(fn (SocialPost $p) => ['id' => $p->ulid, 'idea' => Ideas::shown($p->refresh())])->values()->all(),
        ]]);
    }
}
