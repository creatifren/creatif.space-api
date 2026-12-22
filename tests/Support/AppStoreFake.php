<?php

namespace Tests\Support;

use App\Models\User;
use App\Support\AppStoreBilling;
use Firebase\JWT\JWT;
use Illuminate\Support\Str;

/**
 * Signs App Store data the way Apple does, with a certificate chain of our
 * own: root → intermediate → leaf, the lower two carrying Apple's marker
 * extensions. install() makes the app trust that root.
 */
final class AppStoreFake
{
    public const LEAF = '1.2.840.113635.100.6.11.1';

    public const INTERMEDIATE = '1.2.840.113635.100.6.2.1';

    private const PREFIX = 'space.creatif.app.';

    /** @var array{key: string, x5c: list<string>, root: string}|null */
    private static ?array $good = null;

    public static function install(): void
    {
        self::$good ??= self::chain();
        config(['services.app_store.root_sha256' => self::$good['root']]);
    }

    /**
     * @return array{key: string, x5c: list<string>, root: string} the leaf's key, the chain, the root's fingerprint
     */
    public static function chain(string $leafOid = self::LEAF, string $intermediateOid = self::INTERMEDIATE): array
    {
        $config = tempnam(sys_get_temp_dir(), 'ossl');
        file_put_contents($config, <<<CNF
            [req]
            distinguished_name = dn
            default_bits = 2048
            [dn]
            [root]
            basicConstraints = critical,CA:TRUE
            [intermediate]
            basicConstraints = critical,CA:TRUE
            {$intermediateOid} = ASN1:NULL
            [leaf]
            basicConstraints = critical,CA:FALSE
            {$leafOid} = ASN1:NULL
            CNF);
        $options = ['config' => $config, 'digest_alg' => 'sha256'];
        $newKey = fn () => openssl_pkey_new(['config' => $config, 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $issue = function (string $name, $key, $issuer, $issuerKey, string $section) use ($options) {
            $csr = openssl_csr_new(['commonName' => $name], $key, $options);

            return openssl_csr_sign($csr, $issuer, $issuerKey, 3650, $options + ['x509_extensions' => $section], random_int(1, PHP_INT_MAX));
        };

        $rootKey = $newKey();
        $middleKey = $newKey();
        $leafKey = $newKey();
        $root = $issue('Test Root', $rootKey, null, $rootKey, 'root');
        $middle = $issue('Test Intermediate', $middleKey, $root, $rootKey, 'intermediate');
        $leaf = $issue('Test Leaf', $leafKey, $middle, $middleKey, 'leaf');
        openssl_pkey_export($leafKey, $pem, null, ['config' => $config]);
        unlink($config);

        $der = function ($cert): string {
            openssl_x509_export($cert, $out);

            return (string) preg_replace('/-----[A-Z ]+-----|\s/', '', $out);
        };

        return ['key' => $pem, 'x5c' => [$der($leaf), $der($middle), $der($root)], 'root' => (string) openssl_x509_fingerprint($root, 'sha256')];
    }

    /** @param  array{key: string, x5c: list<string>, root: string}|null  $chain */
    public static function sign(array $payload, ?array $chain = null): string
    {
        $chain ??= self::$good ??= self::chain();

        return JWT::encode($payload + ['signedDate' => self::ms(now())], $chain['key'], 'ES256', null, ['x5c' => $chain['x5c']]);
    }

    public static function ms(\DateTimeInterface $at): int
    {
        return $at->getTimestamp() * 1000;
    }

    /** A signed transaction $user bought: a plan's current period, or a top-up when $product is one. */
    public static function transaction(User $user, string $product = 'pro_monthly', array $with = []): string
    {
        $plan = ! str_starts_with($product, 'credits_');

        return self::sign(array_filter($with + [
            'transactionId' => '2000000000000001',
            'originalTransactionId' => $with['transactionId'] ?? '2000000000000001',
            'bundleId' => 'space.creatif.app',
            'productId' => self::PREFIX.$product,
            'purchaseDate' => self::ms(now()->subMinute()),
            'expiresDate' => $plan ? self::ms(now()->addMonth()) : null,
            'quantity' => 1,
            'type' => $plan ? 'Auto-Renewable Subscription' : 'Consumable',
            'appAccountToken' => AppStoreBilling::accountToken($user),
            'environment' => 'Production',
        ], fn ($v) => $v !== null));
    }

    /** A server notification's body. $status null: not about a subscription. */
    public static function notification(string $type, ?string $transaction, ?int $status = null, array $renewal = [], array $with = []): array
    {
        return ['signedPayload' => self::sign($with + [
            'notificationType' => $type,
            'notificationUUID' => (string) Str::uuid(),
            'version' => '2.0',
            'data' => array_filter([
                'bundleId' => 'space.creatif.app',
                'environment' => 'Production',
                'status' => $status,
                'signedTransactionInfo' => $transaction,
                'signedRenewalInfo' => $status === null ? null : self::sign($renewal + ['autoRenewStatus' => 1]),
            ], fn ($v) => $v !== null),
        ])];
    }
}
