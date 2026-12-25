<?php

declare(strict_types=1);

namespace App\Vpn\Support;

/** استخراج نوع، نام و آدرس سرور از متن کانفیگ؛ برای نمایش در برنامه و گرفتن پینگ از روی دستگاه کاربر. */
final class ConfigInfo
{
    /** @return array{type:string, name:string, host:?string, port:?int} */
    public static function of(string $config): array
    {
        if (str_contains($config, '[Interface]')) {
            preg_match('/^\s*Endpoint\s*=\s*(\S+)/mi', $config, $m);

            return ['type' => 'wireguard', 'name' => 'WireGuard', ...self::split($m[1] ?? '')];
        }
        if (preg_match('/^\s*remote\s+(\S+)(?:\s+(\d+))?/m', $config, $m) === 1) {
            return ['type' => 'openvpn', 'name' => 'OpenVPN', 'host' => $m[1], 'port' => (int) ($m[2] ?? 1194)];
        }
        $type = strtolower((string) strstr($config, '://', true));
        if ($type === '') {
            return ['type' => 'text', 'name' => 'اطلاعات اتصال', 'host' => null, 'port' => null];
        }
        if ($type === 'vmess' && is_array($json = json_decode((string) base64_decode(substr($config, 8), true), true))) {
            return ['type' => 'vmess', 'name' => (string) ($json['ps'] ?? 'VMess'), 'host' => (string) ($json['add'] ?? '') ?: null, 'port' => (int) ($json['port'] ?? 0) ?: null];
        }
        [$link, $fragment] = array_pad(explode('#', $config, 2), 2, '');
        $authority = (string) preg_replace('#[/?].*$#', '', substr($link, strlen($type) + 3));
        if ($type === 'ss' && ! str_contains($authority, '@')) {
            $authority = (string) base64_decode(strtr($authority, '-_', '+/'), true); // قالب قدیمی: کل نشانی base64 است
        }
        $at = strrpos($authority, '@');

        return ['type' => ['ss' => 'shadowsocks', 'hy2' => 'hysteria2'][$type] ?? $type, 'name' => rawurldecode($fragment) ?: strtoupper($type), ...self::split($at === false ? $authority : substr($authority, $at + 1))];
    }

    /** @return array{host:?string, port:?int} */
    private static function split(string $address): array
    {
        if (preg_match('/^\[([0-9a-f:.]+)\](?::(\d+))?$/i', $address, $m) !== 1 && preg_match('/^([^:\s]+)(?::(\d+))?$/', $address, $m) !== 1) {
            return ['host' => null, 'port' => null];
        }

        return ['host' => $m[1], 'port' => isset($m[2]) ? (int) $m[2] : null];
    }
}
