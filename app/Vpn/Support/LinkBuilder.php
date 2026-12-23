<?php

declare(strict_types=1);

namespace App\Vpn\Support;

/** ساخت لینک کانفیگ از روی اطلاعات خام Xray، برای پنل‌هایی که خودشان لینک برنمی‌گردانند. */
final class LinkBuilder
{
    /**
     * @param  array<string,mixed>  $inbound  protocol، port، settings و streamSettings (رشته JSON یا آرایه)
     * @param  array<string,mixed>  $client
     */
    public static function xray(array $inbound, array $client, string $host, string $remark): ?string
    {
        $stream = self::decode($inbound['streamSettings'] ?? []);
        $settings = self::decode($inbound['settings'] ?? []);
        $port = (int) $inbound['port'];
        $proxies = $stream['externalProxy'] ?? [];
        if (! empty($proxies[0]['dest'])) {
            $host = (string) $proxies[0]['dest'];
            $port = (int) ($proxies[0]['port'] ?? $port);
        }
        $address = str_contains($host, ':') && ! str_starts_with($host, '[') ? "[{$host}]" : $host;
        $name = rawurlencode($remark);

        return match ($inbound['protocol'] ?? '') {
            'vless' => 'vless://'.($client['id'] ?? '')."@{$address}:{$port}?".self::query([...self::params($stream), 'encryption' => ($settings['encryption'] ?? '') ?: 'none', 'flow' => $client['flow'] ?? ''])."#{$name}",
            'trojan' => 'trojan://'.rawurlencode((string) ($client['password'] ?? ''))."@{$address}:{$port}?".self::query([...self::params($stream), 'flow' => $client['flow'] ?? ''])."#{$name}",
            'vmess' => self::vmess($stream, $client, $host, $port, $remark),
            'shadowsocks' => self::shadowsocks($settings, $client, $address, $port, $name),
            default => null,
        };
    }

    /**
     * @param  array<string,mixed>  $stream
     * @return array<string,mixed>
     */
    private static function params(array $stream): array
    {
        $network = (string) ($stream['network'] ?? 'tcp');
        $security = (string) ($stream['security'] ?? 'none');
        $params = ['type' => $network, 'security' => $security, ...self::transport($stream, $network)];
        if ($security === 'tls') {
            $tls = $stream['tlsSettings'] ?? [];
            $params += ['sni' => $tls['serverName'] ?? '', 'fp' => $tls['settings']['fingerprint'] ?? $tls['fingerprint'] ?? '', 'alpn' => implode(',', (array) ($tls['alpn'] ?? []))];
        } elseif ($security === 'reality') {
            $r = $stream['realitySettings'] ?? [];
            $params += [
                'pbk' => $r['settings']['publicKey'] ?? $r['publicKey'] ?? '', 'fp' => $r['settings']['fingerprint'] ?? 'chrome', 'sni' => ($r['settings']['serverName'] ?? '') ?: ($r['serverNames'][0] ?? ''),
                'sid' => $r['shortIds'][0] ?? '', 'spx' => $r['settings']['spiderX'] ?? '/',
            ];
        }

        return $params;
    }

    /**
     * @param  array<string,mixed>  $stream
     * @return array<string,mixed>
     */
    private static function transport(array $stream, string $network): array
    {
        $ws = $stream['wsSettings'] ?? [];
        $up = $stream['httpupgradeSettings'] ?? [];
        $x = $stream['xhttpSettings'] ?? $stream['splithttpSettings'] ?? [];
        $tcp = $stream['tcpSettings']['header'] ?? [];

        return match ($network) {
            'ws' => ['path' => $ws['path'] ?? '/', 'host' => $ws['host'] ?? $ws['headers']['Host'] ?? ''],
            'httpupgrade' => ['path' => $up['path'] ?? '/', 'host' => $up['host'] ?? $up['headers']['Host'] ?? ''],
            'xhttp', 'splithttp' => ['path' => $x['path'] ?? '/', 'host' => $x['host'] ?? '', 'mode' => $x['mode'] ?? 'auto'],
            'grpc' => ['serviceName' => $stream['grpcSettings']['serviceName'] ?? '', 'mode' => ! empty($stream['grpcSettings']['multiMode']) ? 'multi' : 'gun', 'authority' => $stream['grpcSettings']['authority'] ?? ''],
            'kcp' => ['headerType' => $stream['kcpSettings']['header']['type'] ?? 'none', 'seed' => $stream['kcpSettings']['seed'] ?? ''],
            default => ($tcp['type'] ?? 'none') === 'http' ? ['headerType' => 'http', 'path' => $tcp['request']['path'][0] ?? '/', 'host' => $tcp['request']['headers']['Host'][0] ?? ''] : [],
        };
    }

    /**
     * @param  array<string,mixed>  $stream
     * @param  array<string,mixed>  $client
     */
    private static function vmess(array $stream, array $client, string $host, int $port, string $remark): string
    {
        $p = self::params($stream);

        return 'vmess://'.base64_encode((string) json_encode([
            'v' => '2', 'ps' => $remark, 'add' => $host, 'port' => $port, 'id' => $client['id'] ?? '', 'aid' => 0, 'scy' => ($client['security'] ?? '') ?: 'auto', 'net' => $p['type'],
            'type' => $p['headerType'] ?? ($p['type'] === 'grpc' ? $p['mode'] : 'none'), 'host' => $p['host'] ?? '', 'path' => $p['path'] ?? $p['serviceName'] ?? $p['seed'] ?? '',
            'tls' => $p['security'] === 'none' ? '' : $p['security'], 'sni' => $p['sni'] ?? '', 'alpn' => $p['alpn'] ?? '', 'fp' => $p['fp'] ?? '',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param  array<string,mixed>  $settings
     * @param  array<string,mixed>  $client
     */
    private static function shadowsocks(array $settings, array $client, string $address, int $port, string $name): string
    {
        $method = (string) (($client['method'] ?? '') ?: ($settings['method'] ?? 'aes-256-gcm'));
        // در Shadowsocks 2022 رمز سرور هم جزو رمز کاربر است
        $password = str_starts_with($method, '2022-') ? ($settings['password'] ?? '').':'.($client['password'] ?? '') : (string) ($client['password'] ?? '');
        $user = rtrim(strtr(base64_encode("{$method}:{$password}"), '+/', '-_'), '=');

        return "ss://{$user}@{$address}:{$port}#{$name}";
    }

    /** @param array<string,mixed> $params */
    private static function query(array $params): string
    {
        return http_build_query(array_filter($params, fn ($v): bool => $v !== '' && $v !== null), '', '&', PHP_QUERY_RFC3986);
    }

    /** @return array<string,mixed> */
    private static function decode(mixed $value): array
    {
        return is_array($value) ? $value : (array) json_decode((string) $value, true);
    }
}
