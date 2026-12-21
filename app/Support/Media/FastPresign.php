<?php

namespace App\Support\Media;

use Illuminate\Filesystem\AwsS3V3Adapter;

/**
 * SigV4 presigned GET for S3-compatible storage (R2), without the SDK's
 * middleware stack.
 *
 * QA-14 (21 Dec 2026): a post list signs four variant links per media item
 * (thumb + feed, webp + jpeg). With 600 posts that is thousands of
 * createPresignedRequest() calls and ~3 s of the answer. The result here is
 * the same signed request (same host, path, X-Amz-* parameters and
 * signature) — tests compare it with the SDK — in a few microseconds: the
 * signing key is derived once per day, region and secret.
 */
final class FastPresign
{
    /** @var array<string, string> signing keys by date|region|secret-hash */
    private static array $keys = [];

    /**
     * $contentSha: the SDK adds X-Amz-Content-Sha256=UNSIGNED-PAYLOAD to S3
     * presigned URLs (as the live links show); AWS's own test vector has none.
     *
     * @param  array{key: string, secret: string, region: string, endpoint: string, bucket: string, path_style: bool, token?: string|null}  $c
     */
    public static function get(array $c, string $objectKey, int $start, int $expiresInSeconds, bool $contentSha = true): string
    {
        $endpoint = parse_url($c['endpoint']);
        $scheme = $endpoint['scheme'] ?? 'https';
        $host = $endpoint['host'] ?? '';
        if (isset($endpoint['port'])) {
            $host .= ':'.$endpoint['port'];
        }
        $encodedKey = implode('/', array_map('rawurlencode', explode('/', $objectKey)));
        if ($c['path_style']) {
            $path = '/'.rawurlencode($c['bucket']).'/'.$encodedKey;
        } else {
            $host = $c['bucket'].'.'.$host;
            $path = '/'.$encodedKey;
        }

        $amzDate = gmdate('Ymd\THis\Z', $start);
        $date = substr($amzDate, 0, 8);
        $region = $c['region'] === '' ? 'us-east-1' : $c['region'];
        $scope = $date.'/'.$region.'/s3/aws4_request';

        $query = [
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => $c['key'].'/'.$scope,
            'X-Amz-Date' => $amzDate,
            'X-Amz-Expires' => (string) $expiresInSeconds,
            'X-Amz-SignedHeaders' => 'host',
        ];
        if ($contentSha) {
            $query['X-Amz-Content-Sha256'] = 'UNSIGNED-PAYLOAD';
        }
        if (! empty($c['token'])) {
            $query['X-Amz-Security-Token'] = $c['token'];
        }
        ksort($query, SORT_STRING);
        $canonicalQuery = implode('&', array_map(
            fn ($k, $v) => rawurlencode($k).'='.rawurlencode($v),
            array_keys($query),
            $query,
        ));

        $canonicalRequest = "GET\n{$path}\n{$canonicalQuery}\nhost:{$host}\n\nhost\nUNSIGNED-PAYLOAD";
        $stringToSign = "AWS4-HMAC-SHA256\n{$amzDate}\n{$scope}\n".hash('sha256', $canonicalRequest);
        $signature = hash_hmac('sha256', $stringToSign, self::signingKey($c['secret'], $date, $region));

        return "{$scheme}://{$host}{$path}?{$canonicalQuery}&X-Amz-Signature={$signature}";
    }

    /**
     * For a Laravel S3 disk with its keys and endpoint in config (R2): the
     * signed GET for $path (the disk root is added). Null when the disk is
     * not like that — the caller then asks the SDK.
     */
    public static function forDisk(mixed $disk, string $path, int $start, int $expiresInSeconds): ?string
    {
        if (! $disk instanceof AwsS3V3Adapter) {
            return null;
        }
        $config = $disk->getConfig();
        if (empty($config['key']) || empty($config['secret']) || empty($config['endpoint']) || empty($config['bucket'])) {
            return null;
        }
        $prefix = trim((string) ($config['root'] ?? ''), '/');

        return self::get([
            'key' => (string) $config['key'],
            'secret' => (string) $config['secret'],
            'region' => (string) ($config['region'] ?? ''),
            'endpoint' => (string) $config['endpoint'],
            'bucket' => (string) $config['bucket'],
            'path_style' => (bool) ($config['use_path_style_endpoint'] ?? false),
            'token' => $config['token'] ?? null,
        ], ($prefix === '' ? '' : $prefix.'/').ltrim($path, '/'), $start, $expiresInSeconds);
    }

    private static function signingKey(string $secret, string $date, string $region): string
    {
        $id = $date.'|'.$region.'|'.hash('sha256', $secret);
        if (! isset(self::$keys[$id])) {
            if (count(self::$keys) > 16) {
                self::$keys = [];
            }
            $k = hash_hmac('sha256', $date, 'AWS4'.$secret, true);
            $k = hash_hmac('sha256', $region, $k, true);
            $k = hash_hmac('sha256', 's3', $k, true);
            self::$keys[$id] = hash_hmac('sha256', 'aws4_request', $k, true);
        }

        return self::$keys[$id];
    }
}
