<?php

declare(strict_types=1);

/*
 * امضای بسته انتشار با Ed25519؛ پنل‌هایی که UPDATE_PUBLIC_KEY دارند فقط بسته امضاشده را نصب می‌کنند.
 *
 *   php scripts/sign.php keygen             ساخت جفت کلید
 *   RELEASE_KEY=... php scripts/sign.php x.zip   چاپ امضا
 */
require __DIR__.'/../vendor/autoload.php';

use phpseclib3\Crypt\EC;
use phpseclib3\Crypt\PublicKeyLoader;

if (($argv[1] ?? '') === 'keygen') {
    $key = EC::createKey('Ed25519');
    $public = $key->getPublicKey()->toString('PKCS8');
    // ۳۲ بایت آخر ساختار DER، خود کلید است
    $raw = substr((string) base64_decode(preg_replace('/-----.*?-----|\s/', '', $public)), -32);
    echo 'UPDATE_PUBLIC_KEY='.base64_encode($raw)."\n";
    echo 'RELEASE_KEY='.base64_encode($key->toString('PKCS8'))."\n";
    fwrite(STDERR, "کلید عمومی در .env نصب‌ها و کلید خصوصی فقط در GitHub Secrets یا سیستم خودتان بماند.\n");
    exit(0);
}
$file = $argv[1] ?? '';
$secret = (string) getenv('RELEASE_KEY');
if (! is_file($file) || $secret === '') {
    fwrite(STDERR, "کاربرد: RELEASE_KEY=... php scripts/sign.php <file.zip>\n");
    exit(1);
}
$key = PublicKeyLoader::loadPrivateKey((string) base64_decode($secret));
echo base64_encode($key->sign((string) hash_file('sha256', $file)))."\n";
