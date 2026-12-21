<?php

use App\Support\Media\FastPresign;
use Aws\S3\S3Client;

// QA-14: FastPresign must sign exactly what the SDK signs.

it('matches the AWS SigV4 presigned URL test vector', function () {
    $url = FastPresign::get([
        'key' => 'AKIAIOSFODNN7EXAMPLE',
        'secret' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
        'region' => 'us-east-1',
        'endpoint' => 'https://s3.amazonaws.com',
        'bucket' => 'examplebucket',
        'path_style' => false,
    ], 'test.txt', gmmktime(0, 0, 0, 5, 24, 2013), 86400, false);

    expect($url)->toEndWith('X-Amz-Signature=aeeed9bbccd4d02ee5c0109b86d86835f995330da4c265957d157751f604d404');
});

it('signs the same request as the SDK for R2-style storage', function (bool $pathStyle, string $key) {
    $c = [
        'key' => 'AKIDEXAMPLE',
        'secret' => 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY',
        'region' => 'auto',
        'endpoint' => 'https://abc123.r2.cloudflarestorage.com',
        'bucket' => 'creatif-space',
        'path_style' => $pathStyle,
    ];
    $client = new S3Client([
        'version' => 'latest',
        'region' => 'auto',
        'endpoint' => $c['endpoint'],
        'use_path_style_endpoint' => $pathStyle,
        'credentials' => ['key' => $c['key'], 'secret' => $c['secret']],
    ]);
    $start = 1797800000;
    $expires = $start + 36 * 3600;
    $sdk = (string) $client->createPresignedRequest(
        $client->getCommand('GetObject', ['Bucket' => $c['bucket'], 'Key' => $key]),
        $expires,
        ['start_time' => $start],
    )->getUri();
    $ours = FastPresign::get($c, $key, $start, $expires - $start);

    $norm = function (string $u): array {
        $p = parse_url($u);
        parse_str($p['query'] ?? '', $q);
        ksort($q);

        return [$p['scheme'].'://'.$p['host'].$p['path'], $q];
    };
    expect($norm($ours))->toBe($norm($sdk));
})->with([
    [true, 'u/01M4MWS19PWZFDW6TVBPFSP0K8/v/tok/thumb.webp'],
    [true, 'u/x/My File (1).jpg'],
    [false, 'a+b/ç é.png'],
]);
