<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ActivityAction;
use App\Enums\SocialPostApproval;
use App\Enums\SocialPostStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\SocialPostResource;
use App\Models\Activity;
use App\Models\SocialPost;
use App\Models\SocialPostComment;
use App\Models\SocialPostVersion;
use App\Models\User;
use App\Support\PostVersions;
use App\Support\SocialPostRelay;
use App\Support\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * v1.32 Version history + "Edit an approved post" (pre-live round, 20 Dec):
 * after editing an approved post the owner picks Keep it approved (goes out
 * at its time; recorded as "Edited after approval", shown to the client in
 * "What changed") or Send back to client (Waiting again).
 */
class PostVersionController extends Controller
{
    public const EDITED_AFTER_APPROVAL = 'Edited after approval';

    public const SENT_BACK = 'Edited and sent back for approval';

    public function index(Request $request, SocialPost $socialPost): JsonResponse
    {
        Gate::allowIf(fn ($user) => Workspace::contains($user, $socialPost->user_id));

        $versions = $socialPost->versions()->with('author:id,name')->limit(50)->get();

        return response()->json(['data' => $versions->map(fn (SocialPostVersion $v) => PostVersions::toArray($v))->values()->all()]);
    }

    public function editApproved(Request $request, SocialPost $socialPost, SocialPostRelay $relay): SocialPostResource|JsonResponse
    {
        Gate::allowIf(fn ($user) => Workspace::contains($user, $socialPost->user_id) && Workspace::canWrite($user));
        $validated = $request->validate(['choice' => ['required', 'in:keep,back']]);

        return SocialPostRelay::whileNotSending($socialPost, function () use ($request, $socialPost, $relay, $validated): SocialPostResource|JsonResponse {
            if ($socialPost->status !== SocialPostStatus::Scheduled || $socialPost->approval !== SocialPostApproval::Approved) {
                return response()->json(['message' => 'Only an approved post that has not gone out yet can be kept or sent back.', 'code' => 'not_approved'], 409);
            }
            if ($socialPost->scheduled_at !== null && $socialPost->scheduled_at->isPast()) {
                return response()->json(['message' => 'This post’s time has passed.', 'code' => 'past'], 409);
            }

            $user = $request->user();

            if ($validated['choice'] === 'keep') {
                PostVersions::record($socialPost, 'edited_kept', $user->id);
                $this->note($socialPost, $user, self::EDITED_AFTER_APPROVAL);

                return new SocialPostResource($socialPost->load('targets.account'));
            }

            // Back to the client: take it back from the relay first (Credits
            // return), then it waits again — and does not go out until approved.
            if ($socialPost->provider_post_id !== null) {
                $relay->recall($socialPost, 'Sent back to the client after an edit');
            }
            DB::transaction(function () use ($socialPost) {
                $socialPost->update(['approval' => SocialPostApproval::Client, 'approval_by' => null, 'approval_at' => null]);
            });
            $this->note($socialPost, $user, self::SENT_BACK);

            return new SocialPostResource($socialPost->refresh()->load('targets.account'));
        });
    }

    private function note(SocialPost $post, User $user, string $body): void
    {
        SocialPostComment::create([
            'social_post_id' => $post->id,
            'user_id' => $user->id,
            'author_name' => $user->name,
            'role' => 'EDITOR',
            'body' => $body,
        ]);
        Activity::log($user, ActivityAction::PostRevise, $body, 'social_post', $post->ulid);
    }
}
