<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\SocialAccount;
use App\Models\SocialPost;
use App\Support\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * v1.32 Space (the brainstorm board, was "Board" / Planboard — not the
 * parked Gallery/Blog "Spaces"): where cards (posts or free notes) and
 * account circles sit. One board per workspace; PUT replaces it whole.
 */
class SpaceBoardController extends Controller
{
    private const MAX_CARDS = 500;

    private const MAX_HUBS = 100;

    private const LIMIT = 100000;

    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->board(Workspace::owner($request->user())->id)]);
    }

    public function update(Request $request): JsonResponse
    {
        abort_unless(Workspace::canWrite($request->user()), 403);
        $owner = Workspace::owner($request->user());
        $l = self::LIMIT;

        $validated = $request->validate([
            'cards' => ['present', 'array', 'max:'.self::MAX_CARDS],
            'cards.*.post_id' => ['nullable', 'string', 'max:26'],
            'cards.*.note' => ['nullable', 'string', 'max:2000'],
            'cards.*.color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'cards.*.x' => ['required', 'integer', "between:-{$l},{$l}"],
            'cards.*.y' => ['required', 'integer', "between:-{$l},{$l}"],
            'hubs' => ['present', 'array', 'max:'.self::MAX_HUBS],
            'hubs.*.account_id' => ['required', 'string', 'max:26', 'distinct'],
            'hubs.*.x' => ['required', 'integer', "between:-{$l},{$l}"],
            'hubs.*.y' => ['required', 'integer', "between:-{$l},{$l}"],
        ]);

        $postIds = SocialPost::query()
            ->whereIn('user_id', Workspace::memberIds($owner))
            ->whereIn('ulid', array_values(array_filter(array_column($validated['cards'], 'post_id'))))
            ->pluck('id', 'ulid');
        $accountIds = SocialAccount::query()
            ->where('user_id', $owner->id)
            ->whereIn('ulid', array_column($validated['hubs'], 'account_id'))
            ->pluck('id', 'ulid');
        $now = now();

        DB::transaction(function () use ($owner, $validated, $postIds, $accountIds, $now) {
            DB::table('space_cards')->where('user_id', $owner->id)->delete();
            DB::table('space_hubs')->where('user_id', $owner->id)->delete();

            $cards = [];
            $seen = [];
            foreach ($validated['cards'] as $card) {
                $postId = isset($card['post_id']) ? $postIds->get($card['post_id']) : null;
                // One card per post: the first wins.
                if ($postId !== null && isset($seen[$postId])) {
                    continue;
                }
                if ($postId !== null) {
                    $seen[$postId] = true;
                }
                // A card names a post of this workspace, or is a note; else it is dropped.
                if ($postId === null && trim((string) ($card['note'] ?? '')) === '') {
                    continue;
                }
                $cards[] = ['user_id' => $owner->id, 'social_post_id' => $postId, 'note' => $postId === null ? $card['note'] : ($card['note'] ?? null),
                    'color' => $card['color'] ?? null, 'x' => $card['x'], 'y' => $card['y'], 'created_at' => $now, 'updated_at' => $now];
            }
            foreach (array_chunk($cards, 200) as $chunk) {
                DB::table('space_cards')->insert($chunk);
            }

            $hubs = [];
            foreach ($validated['hubs'] as $hub) {
                if (($id = $accountIds->get($hub['account_id'])) !== null) {
                    $hubs[] = ['user_id' => $owner->id, 'social_account_id' => $id, 'x' => $hub['x'], 'y' => $hub['y'], 'created_at' => $now, 'updated_at' => $now];
                }
            }
            if ($hubs !== []) {
                DB::table('space_hubs')->insert($hubs);
            }
        });

        return response()->json(['data' => $this->board($owner->id)]);
    }

    /** @return array{cards: list<array<string, mixed>>, hubs: list<array<string, mixed>>} */
    private function board(int $ownerId): array
    {
        $cards = DB::table('space_cards')
            ->leftJoin('social_posts', 'social_posts.id', '=', 'space_cards.social_post_id')
            ->where('space_cards.user_id', $ownerId)
            ->orderBy('space_cards.id')
            ->get(['space_cards.id', 'social_posts.ulid as post_id', 'space_cards.note', 'space_cards.color', 'space_cards.x', 'space_cards.y']);
        $hubs = DB::table('space_hubs')
            ->join('social_accounts', 'social_accounts.id', '=', 'space_hubs.social_account_id')
            ->where('space_hubs.user_id', $ownerId)
            ->whereNull('social_accounts.removed_at')
            ->orderBy('space_hubs.id')
            ->get(['social_accounts.ulid as account_id', 'space_hubs.x', 'space_hubs.y']);

        return [
            'cards' => $cards->map(fn ($c) => ['id' => (int) $c->id, 'post_id' => $c->post_id, 'note' => $c->note, 'color' => $c->color, 'x' => (int) $c->x, 'y' => (int) $c->y])->values()->all(),
            'hubs' => $hubs->map(fn ($h) => ['account_id' => $h->account_id, 'x' => (int) $h->x, 'y' => (int) $h->y])->values()->all(),
        ];
    }
}
