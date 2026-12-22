<?php

namespace App\Support;

use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Apple Push Notification service, for the iPhone app (the Android app goes
 * through Fcm). Token-based: a .p8 key from the Apple Developer account
 * (APNS_KEY: a path to the file, or its text), its key id and the team id.
 * Any of them missing or unreadable = push to iPhones is off (no errors).
 */
class Apns
{
    /** Apple refuses a provider token older than an hour, and one renewed more than every 20 minutes. */
    private const TOKEN_MINUTES = 40;

    /** @return array{key: string, key_id: string, team_id: string, topic: string}|null */
    public static function credentials(): ?array
    {
        $key = trim((string) config('services.apns.key'));
        if ($key !== '' && ! str_contains($key, 'PRIVATE KEY')) {
            $key = is_file($key) && is_readable($key) ? (string) file_get_contents($key) : '';
        }
        $keyId = (string) config('services.apns.key_id');
        $teamId = (string) config('services.apns.team_id');
        $topic = (string) config('services.apple.client_id');
        if (! str_contains($key, 'PRIVATE KEY') || $keyId === '' || $teamId === '' || $topic === '') {
            return null;
        }

        return ['key' => $key, 'key_id' => $keyId, 'team_id' => $teamId, 'topic' => $topic];
    }

    public static function configured(): bool
    {
        return self::credentials() !== null;
    }

    /**
     * Send one notification to one iPhone. Answers Fcm::SENT, GONE or FAILED.
     *
     * @param  array<string, string>  $data
     */
    public static function send(string $token, string $title, string $body, array $data = []): string
    {
        $creds = self::credentials();
        if ($creds === null || preg_match('/^[0-9a-f]{32,200}$/i', $token) !== 1) {
            return Fcm::FAILED;
        }
        try {
            $res = Http::withToken(self::providerToken($creds), 'bearer')
                ->withHeaders(['apns-topic' => $creds['topic'], 'apns-push-type' => 'alert', 'apns-priority' => '10'])
                // APNs speaks HTTP/2 only.
                ->withOptions(['version' => 2.0])
                ->timeout(10)
                ->post('https://'.self::host().'/3/device/'.$token, [
                    ...$data,
                    'aps' => ['alert' => ['title' => $title, 'body' => $body], 'sound' => 'default'],
                ]);
        } catch (Throwable $e) {
            Log::warning('apns.send_failed', ['error' => $e->getMessage()]);

            return Fcm::FAILED;
        }
        if ($res->successful()) {
            return Fcm::SENT;
        }
        $reason = (string) $res->json('reason', '');
        if ($res->status() === 410 || in_array($reason, ['BadDeviceToken', 'Unregistered', 'DeviceTokenNotForTopic'], true)) {
            return Fcm::GONE;
        }
        Log::warning('apns.send_refused', ['status' => $res->status(), 'reason' => $reason]);

        return Fcm::FAILED;
    }

    /** Builds run from Xcode register with the sandbox; TestFlight and the App Store with production. */
    private static function host(): string
    {
        return config('services.apns.sandbox') ? 'api.sandbox.push.apple.com' : 'api.push.apple.com';
    }

    /** @param  array{key: string, key_id: string, team_id: string, topic: string}  $creds */
    private static function providerToken(array $creds): string
    {
        return Cache::remember('apns:provider:'.sha1($creds['key_id'].$creds['team_id']), now()->addMinutes(self::TOKEN_MINUTES),
            fn (): string => JWT::encode(['iss' => $creds['team_id'], 'iat' => time()], $creds['key'], 'ES256', $creds['key_id']));
    }
}
