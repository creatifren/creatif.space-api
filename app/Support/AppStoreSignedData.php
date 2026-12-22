<?php

namespace App\Support;

use App\Exceptions\InvalidAppStoreData;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Throwable;

/**
 * Verifies what the App Store signs (StoreKit 2 transactions, renewal info,
 * server notifications): a JWS whose header carries its certificate chain.
 *
 * Trusted only when the chain is leaf → intermediate → Apple Root CA - G3
 * (pinned by fingerprint), each signed by the next, each valid when the data
 * was signed, and both lower certificates carry Apple's markers for this
 * very use. The markers matter: Apple issues other certificates under the
 * same root, to people who are not the App Store.
 */
class AppStoreSignedData
{
    /** Marker extension of the certificate that signs App Store receipts. */
    private const LEAF_OID = '1.2.840.113635.100.6.11.1';

    /** Marker extension of Apple's Worldwide Developer Relations intermediate. */
    private const INTERMEDIATE_OID = '1.2.840.113635.100.6.2.1';

    /**
     * The payload, once Apple's signature on it is proven.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidAppStoreData
     */
    public function verify(string $jws): array
    {
        $parts = explode('.', $jws);
        if (count($parts) !== 3) {
            throw new InvalidAppStoreData('not a JWS');
        }
        $header = self::json($parts[0]);
        $claims = self::json($parts[1]);
        $chain = $header['x5c'] ?? null;
        if (($header['alg'] ?? null) !== 'ES256' || ! is_array($chain) || count($chain) !== 3) {
            throw new InvalidAppStoreData('wrong alg or chain');
        }
        $signedMs = $claims['signedDate'] ?? null;
        if (! is_int($signedMs)) {
            throw new InvalidAppStoreData('no signedDate');
        }

        try {
            $payload = JWT::decode($jws, new Key(self::leafKey(array_values($chain), intdiv($signedMs, 1000)), 'ES256'));
        } catch (InvalidAppStoreData $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new InvalidAppStoreData('bad signature: '.class_basename($e));
        }

        return (array) json_decode((string) json_encode($payload), true);
    }

    /**
     * The leaf's public key (PEM), after the chain above it checked out.
     *
     * @param  list<mixed>  $chain  base64 DER, leaf first
     */
    private static function leafKey(array $chain, int $signedAt): string
    {
        $pems = array_map(static function (mixed $der): string {
            if (! is_string($der) || base64_decode($der, true) === false) {
                throw new InvalidAppStoreData('unreadable certificate');
            }

            return "-----BEGIN CERTIFICATE-----\n".chunk_split($der, 64, "\n")."-----END CERTIFICATE-----\n";
        }, $chain);
        [$leaf, $intermediate, $root] = $pems;

        $fingerprint = openssl_x509_fingerprint($root, 'sha256');
        if (! is_string($fingerprint) || ! hash_equals((string) config('services.app_store.root_sha256'), $fingerprint)) {
            throw new InvalidAppStoreData('not Apple’s root');
        }

        foreach ([[$leaf, $intermediate], [$intermediate, $root]] as [$cert, $issuer]) {
            $issuerKey = openssl_pkey_get_public($issuer);
            if ($issuerKey === false || openssl_x509_verify($cert, $issuerKey) !== 1) {
                throw new InvalidAppStoreData('broken chain');
            }
        }

        foreach ([[$leaf, self::LEAF_OID, false], [$intermediate, self::INTERMEDIATE_OID, true]] as [$cert, $oid, $isCa]) {
            $info = openssl_x509_parse($cert);
            if ($info === false || ! array_key_exists($oid, $info['extensions'] ?? [])) {
                throw new InvalidAppStoreData('certificate not for the App Store');
            }
            if ($isCa && ! str_contains((string) ($info['extensions']['basicConstraints'] ?? ''), 'CA:TRUE')) {
                throw new InvalidAppStoreData('issuer is not a CA');
            }
            if ($signedAt < $info['validFrom_time_t'] || $signedAt > $info['validTo_time_t']) {
                throw new InvalidAppStoreData('certificate out of date');
            }
        }

        $key = openssl_pkey_get_public($leaf);
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if ($details === false) {
            throw new InvalidAppStoreData('unreadable key');
        }

        return $details['key'];
    }

    /** @return array<string, mixed> */
    private static function json(string $part): array
    {
        $data = json_decode((string) base64_decode(strtr($part, '-_', '+/'), true), true);

        return is_array($data) ? $data : throw new InvalidAppStoreData('unreadable JWS');
    }
}
