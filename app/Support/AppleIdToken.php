<?php

namespace App\Support;

use App\Actions\Auth\GoogleIdentity;
use App\Exceptions\InvalidAppleIdToken;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Verifies the ID token of Sign in with Apple against Apple's published
 * keys. The iPhone app gets it from AuthenticationServices, so `aud` is the
 * app's bundle id (services.apple.client_id). Checked: RS256 signature by
 * `kid`, `iss`, `aud`, `exp`/`iat` (60 s leeway), a verified `email`, `sub`.
 *
 * The email may be a private relay address (…@privaterelay.appleid.com):
 * Apple forwards mail sent to it, so it is an address like any other.
 */
class AppleIdToken
{
    public const JWKS_URL = 'https://appleid.apple.com/auth/keys';

    public const ISSUER = 'https://appleid.apple.com';

    private const LEEWAY_SECONDS = 60;

    private const CACHE_KEY = 'apple-id-token:jwks';

    private const CACHE_SECONDS = 3600;

    /** An unknown kid forces a refresh at most this often. */
    private const FORCED_REFRESH_KEY = 'apple-id-token:jwks-forced';

    private const FORCED_REFRESH_SECONDS = 30;

    /**
     * @throws InvalidAppleIdToken the token is not one we accept
     * @throws RuntimeException Apple's key set could not be fetched
     */
    public function verify(string $token): GoogleIdentity
    {
        $claims = $this->claims($token);

        if (($claims['iss'] ?? null) !== self::ISSUER) {
            throw new InvalidAppleIdToken('wrong iss');
        }
        $audience = (string) config('services.apple.client_id');
        if ($audience === '' || ($claims['aud'] ?? null) !== $audience) {
            throw new InvalidAppleIdToken('wrong aud');
        }
        if (! is_numeric($claims['exp'] ?? null) || ! is_numeric($claims['iat'] ?? null)) {
            throw new InvalidAppleIdToken('no exp or iat');
        }

        $sub = $claims['sub'] ?? null;
        if (! is_string($sub) || $sub === '' || strlen($sub) > 64) {
            throw new InvalidAppleIdToken('no sub');
        }
        $email = $claims['email'] ?? null;
        if (! is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidAppleIdToken('no email');
        }
        // Apple sends a boolean or a string.
        $verified = $claims['email_verified'] ?? null;
        if ($verified !== true && $verified !== 'true') {
            throw new InvalidAppleIdToken('email not verified');
        }

        return new GoogleIdentity(id: $sub, email: $email, provider: 'apple');
    }

    /** @return array<string, mixed> */
    private function claims(string $token): array
    {
        $kid = $this->kid($token);

        $cached = Cache::get(self::CACHE_KEY);
        $jwks = is_array($cached) ? $cached : $this->fetchKeySet();
        // Apple rotated its keys since we cached them: refresh once.
        if (is_array($cached) && ! $this->holds($jwks, $kid) && Cache::add(self::FORCED_REFRESH_KEY, true, self::FORCED_REFRESH_SECONDS)) {
            $jwks = $this->fetchKeySet();
        }
        if (! $this->holds($jwks, $kid)) {
            throw new InvalidAppleIdToken('unknown kid');
        }

        $leeway = JWT::$leeway;
        $timestamp = JWT::$timestamp;
        JWT::$leeway = self::LEEWAY_SECONDS;
        JWT::$timestamp = now()->getTimestamp();

        try {
            $payload = JWT::decode($token, JWK::parseKeySet($jwks, 'RS256'));
        } catch (Throwable $e) {
            throw new InvalidAppleIdToken('rejected: '.class_basename($e).': '.$e->getMessage());
        } finally {
            JWT::$leeway = $leeway;
            JWT::$timestamp = $timestamp;
        }

        return json_decode((string) json_encode($payload), true) ?: [];
    }

    private function kid(string $token): string
    {
        $parts = explode('.', $token);
        try {
            $header = count($parts) === 3 ? json_decode(JWT::urlsafeB64Decode($parts[0]), true, 8, JSON_THROW_ON_ERROR) : null;
        } catch (Throwable) {
            $header = null;
        }
        if (! is_array($header)) {
            throw new InvalidAppleIdToken('malformed');
        }
        if (($header['alg'] ?? null) !== 'RS256') {
            throw new InvalidAppleIdToken('alg is not RS256');
        }
        $kid = $header['kid'] ?? null;

        return is_string($kid) && $kid !== '' ? $kid : throw new InvalidAppleIdToken('no kid');
    }

    /** @param  array<string, mixed>  $jwks */
    private function holds(array $jwks, string $kid): bool
    {
        foreach ($jwks['keys'] ?? [] as $key) {
            if (is_array($key) && ($key['kid'] ?? null) === $kid) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function fetchKeySet(): array
    {
        try {
            $response = Http::timeout(5)->acceptJson()->get(self::JWKS_URL);
        } catch (ConnectionException $e) {
            throw new RuntimeException('Apple key set unreachable: '.$e->getMessage(), 0, $e);
        }

        $jwks = $response->json();
        if (! $response->successful() || ! is_array($jwks) || ! is_array($jwks['keys'] ?? null)) {
            throw new RuntimeException('Apple key set unusable (HTTP '.$response->status().')');
        }

        Cache::put(self::CACHE_KEY, $jwks, self::CACHE_SECONDS);

        return $jwks;
    }
}
