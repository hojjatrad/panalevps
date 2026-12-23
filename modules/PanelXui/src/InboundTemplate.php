<?php

declare(strict_types=1);

namespace Modules\PanelXui;

use App\Vpn\PanelException;
use phpseclib3\Crypt\EC;
use phpseclib3\Crypt\EC\PrivateKey;

/** تنظیمات Xray برای الگوهای آماده Inbound؛ کلیدها همین‌جا و برای هر اینباند جدا ساخته می‌شوند. */
final class InboundTemplate
{
    /**
     * @param  array<string,mixed>  $in
     * @return array{protocol:string, settings:array<string,mixed>, streamSettings:array<string,mixed>, sniffing:array<string,mixed>}
     */
    public static function make(string $preset, array $in): array
    {
        $sniffing = ['enabled' => true, 'destOverride' => ['http', 'tls', 'quic']];
        $tcp = ['network' => 'tcp', 'security' => 'none', 'tcpSettings' => ['acceptProxyProtocol' => false, 'header' => ['type' => 'none']]];
        $ws = ['network' => 'ws', ...self::tls($in, false), 'wsSettings' => ['acceptProxyProtocol' => false, 'path' => '/'.ltrim((string) ($in['path'] ?? ''), '/'), 'host' => (string) ($in['host'] ?? ''), 'headers' => (object) []]];

        [$protocol, $settings, $stream] = match ($preset) {
            'vless_reality' => ['vless', ['clients' => [], 'decryption' => 'none', 'fallbacks' => []], ['network' => 'tcp', 'security' => 'reality', 'realitySettings' => self::reality((string) ($in['sni'] ?? '')), 'tcpSettings' => $tcp['tcpSettings']]],
            'vless_ws' => ['vless', ['clients' => [], 'decryption' => 'none', 'fallbacks' => []], $ws],
            'vmess_ws' => ['vmess', ['clients' => []], $ws],
            'trojan_tls' => ['trojan', ['clients' => [], 'fallbacks' => []], [...$tcp, ...self::tls($in, true)]],
            'shadowsocks' => ['shadowsocks', ['method' => '2022-blake3-aes-256-gcm', 'password' => base64_encode(random_bytes(32)), 'network' => 'tcp,udp', 'clients' => []], $tcp],
            default => throw new PanelException('rejected', 'این الگوی اینباند شناخته‌شده نیست.'),
        };

        return ['protocol' => $protocol, 'settings' => $settings, 'streamSettings' => $stream, 'sniffing' => $sniffing];
    }

    /**
     * @param  array<string,mixed>  $in
     * @return array<string,mixed>
     */
    private static function tls(array $in, bool $required): array
    {
        [$cert, $key] = [trim((string) ($in['cert'] ?? '')), trim((string) ($in['key'] ?? ''))];
        if ($cert === '' || $key === '') {
            return $required ? throw new PanelException('rejected', 'برای این الگو مسیر فایل گواهی و کلید روی سرور لازم است.', 'مثلاً /root/cert/example.com/fullchain.pem و privkey.pem') : ['security' => 'none'];
        }

        return ['security' => 'tls', 'tlsSettings' => ['serverName' => (string) ($in['host'] ?? $in['sni'] ?? ''), 'minVersion' => '1.2', 'maxVersion' => '1.3', 'alpn' => ['h2', 'http/1.1'], 'certificates' => [['certificateFile' => $cert, 'keyFile' => $key, 'ocspStapling' => 3600]], 'settings' => ['allowInsecure' => false, 'fingerprint' => 'chrome']]];
    }

    /** @return array<string,mixed> */
    private static function reality(string $sni): array
    {
        $sni = strtolower(trim($sni)) ?: 'www.nvidia.com';
        if (preg_match('/^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/', $sni) !== 1) {
            throw new PanelException('rejected', 'دامنه پوششی Reality درست نیست.', 'فقط نام دامنه را بنویسید، مثل www.nvidia.com');
        }
        [$private, $public] = self::keyPair();
        $short = [bin2hex(random_bytes(4)), bin2hex(random_bytes(8))];

        return ['show' => false, 'xver' => 0, 'target' => $sni.':443', 'dest' => $sni.':443', 'serverNames' => [$sni], 'privateKey' => $private, 'minClient' => '', 'maxClient' => '', 'maxTimediff' => 0, 'shortIds' => $short, 'settings' => ['publicKey' => $public, 'fingerprint' => 'chrome', 'serverName' => '', 'spiderX' => '/']];
    }

    /** @return array{0:string,1:string} کلید خصوصی و عمومی X25519 به شکلی که Xray می‌خواند (base64url بدون =) */
    private static function keyPair(): array
    {
        $key = EC::createKey('Curve25519');
        assert($key instanceof PrivateKey);
        $encode = fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

        return [$encode((string) $key->toString('MontgomeryPrivate')), $encode((string) $key->getEncodedCoordinates())];
    }
}
