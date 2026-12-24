<?php

namespace App\Support;

use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sign in with Apple beyond the ID token: the refresh token Apple gives for
 * the app's one-time authorization code, kept only to end the sign-in when
 * the account is deleted (App Store guideline 5.1.1(v)).
 *
 * Needs a .p8 key with "Sign in with Apple" on it (APPLE_SIGNIN_KEY: a path
 * to the file, or its text; APPLE_SIGNIN_KEY_ID; APPLE_TEAM_ID). Without them
 * nothing is asked of Apple and nothing is stored. Never throws: signing in
 * and deleting an account go on without it.
 */
final class AppleTokens
{
    private const HOST = 'https://appleid.apple.com';

    /** Trade the app's authorization code (valid five minutes) for the refresh token. */
    public static function remember(User $user, mixed $code): void
    {
        if (! is_string($code) || $code === '' || strlen($code) > 1024) {
            return;
        }
        try {
            $client = self::client();
            if ($client === null) {
                return;
            }
            $res = Http::asForm()->timeout(5)->post(self::HOST.'/auth/token', [
                ...$client, 'code' => $code, 'grant_type' => 'authorization_code',
            ]);
            $token = $res->json('refresh_token');
            if (! $res->successful() || ! is_string($token) || $token === '') {
                Log::warning('auth.apple_code_refused', ['status' => $res->status(), 'error' => $res->json('error')]);

                return;
            }
            // On its own row, not on $user: a failure here must not ride along on the sign-in's save.
            User::query()->findOrFail($user->id)->forceFill(['apple_refresh_token' => $token])->saveQuietly();
        } catch (Throwable $e) {
            Log::warning('auth.apple_code_failed', ['error' => class_basename($e)]);
        }
    }

    /** End this app's Sign in with Apple for a person. True when there is nothing left to end. */
    public static function revoke(User $user): bool
    {
        try {
            $token = $user->apple_refresh_token;
            if (! is_string($token) || $token === '') {
                return true;
            }
            $client = self::client();
            $res = $client === null ? null : Http::asForm()->timeout(10)->post(self::HOST.'/auth/revoke', [
                ...$client, 'token' => $token, 'token_type_hint' => 'refresh_token',
            ]);
            if ($res?->successful()) {
                return true;
            }
            Log::error('auth.apple_revoke_failed', ['user' => $user->ulid, 'status' => $res?->status(), 'error' => $res?->json('error')]);
        } catch (Throwable $e) {
            Log::error('auth.apple_revoke_failed', ['user' => $user->ulid, 'error' => class_basename($e)]);
        }

        return false;
    }

    /** @return array{client_id: string, client_secret: string}|null */
    private static function client(): ?array
    {
        $key = trim((string) config('services.apple.key'));
        if ($key !== '' && ! str_contains($key, 'PRIVATE KEY')) {
            $key = is_file($key) && is_readable($key) ? (string) file_get_contents($key) : '';
        }
        $keyId = (string) config('services.apple.key_id');
        $teamId = (string) config('services.apns.team_id');
        $clientId = (string) config('services.apple.client_id');
        if (! str_contains($key, 'PRIVATE KEY') || $keyId === '' || $teamId === '' || $clientId === '') {
            return null;
        }
        $now = now()->getTimestamp();
        try {
            $secret = JWT::encode(['iss' => $teamId, 'iat' => $now, 'exp' => $now + 300, 'aud' => self::HOST, 'sub' => $clientId], $key, 'ES256', $keyId);
        } catch (Throwable $e) {
            Log::error('auth.apple_key_unusable', ['error' => class_basename($e)]);

            return null;
        }

        return ['client_id' => $clientId, 'client_secret' => $secret];
    }
}
