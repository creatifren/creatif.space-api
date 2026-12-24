<?php

namespace App\Support;

use App\Enums\SocialPostTargetStatus;
use App\Models\SocialPost;
use App\Models\SocialPostTarget;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * The confirm_token of a send preview (MCP M2).
 *
 * GET /social-posts/{post}/send-preview hands one out; a send made with a
 * bearer token (connected app or API key) must bring it back. It is an
 * HMAC (app key) over the user, the post, its destinations (target ids),
 * the Credit price and the client who approves first, valid ten minutes: if any of those moved since the
 * user saw the preview, the send is refused as preview_stale (409) and the
 * user has to see the new numbers first. The app, signed in with the
 * session cookie, never needs one.
 *
 * A retry (GET /social-posts/{post}/retry-preview) gets its own kind of
 * token, over the failed destinations only: a send token cannot confirm a
 * retry, nor the other way round.
 */
final class SendConfirmation
{
    public const TTL_MINUTES = 10;

    public const SEND = 'send';

    public const RETRY = 'retry';

    /** A bearer-token caller (MCP / API key) — the same test the daily cap uses. */
    public static function viaToken(Request $request): bool
    {
        return $request->attributes->has('mcp_token') || $request->bearerToken() !== null;
    }

    /**
     * The post's destinations in a fixed order, each with its Credit price.
     *
     * @return list<array{target: SocialPostTarget, credits: int}>
     */
    public static function priced(SocialPost $post, string $kind = self::SEND): array
    {
        return $post->targets()->with('account')->orderBy('id')
            ->when($kind === self::RETRY, fn ($q) => $q->where('status', SocialPostTargetStatus::Failed))
            ->get()
            ->map(fn (SocialPostTarget $t) => ['target' => $t, 'credits' => Credits::priceFor($post, $t)])
            ->values()
            ->all();
    }

    public static function issue(User $user, SocialPost $post, string $kind = self::SEND): string
    {
        $body = self::encode(self::claims($user, $post, $kind) + ['exp' => now()->addMinutes(self::TTL_MINUTES)->getTimestamp()]);

        return $body.'.'.self::sign($body);
    }

    /** Does the token confirm what this send would do right now? */
    public static function matches(User $user, SocialPost $post, string $token, string $kind = self::SEND): bool
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2 || ! hash_equals(self::sign($parts[0]), $parts[1])) {
            return false;
        }

        $claims = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/'), true), true);
        if (! is_array($claims) || ! is_int($claims['exp'] ?? null) || $claims['exp'] < now()->getTimestamp()) {
            return false;
        }
        unset($claims['exp']);

        return $claims === self::claims($user, $post, $kind);
    }

    /**
     * @return array<string, int|string|list<int>>
     */
    private static function claims(User $user, SocialPost $post, string $kind): array
    {
        $priced = self::priced($post, $kind);
        $asking = $kind === self::SEND ? SharePlan::askingLabel($post) : null;

        return [
            'u' => $user->id,
            'p' => $post->ulid,
            't' => array_map(fn ($p) => $p['target']->id, $priced),
            'c' => (int) array_sum(array_column($priced, 'credits')),
            // Send tokens keep their old shape.
            ...($kind === self::RETRY ? ['k' => self::RETRY] : []),
            // Who approves first, when a client does: if that changed since the
            // preview, the user sees a new one before anything goes out or waits.
            ...($asking === null ? [] : ['a' => $asking->ulid.':'.$asking->approver_email]),
        ];
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private static function encode(array $claims): string
    {
        return rtrim(strtr(base64_encode((string) json_encode($claims)), '+/', '-_'), '=');
    }

    private static function sign(string $body): string
    {
        return hash_hmac('sha256', 'send-confirmation|'.$body, (string) config('app.key'));
    }
}
