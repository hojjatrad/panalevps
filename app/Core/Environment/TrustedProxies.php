<?php

declare(strict_types=1);

namespace App\Core\Environment;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * پروکسی‌هایی که سرآیند آی‌پی واقعی کاربر از آن‌ها پذیرفته می‌شود. اعتماد به همه (*) یعنی هر کسی که آی‌پی اصلی سرور را
 * بداند می‌تواند آی‌پی خودش را جعل کند و از محدودیت‌ها رد شود؛ پس حالت auto فقط Cloudflare و شبکه داخلی را می‌پذیرد.
 */
final class TrustedProxies
{
    /** https://www.cloudflare.com/ips/ */
    private const CLOUDFLARE = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    private const INTERNAL = ['127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '::1/128', 'fc00::/7'];

    /** @return string|list<string> مقدار مناسب برای لاراول از روی TRUSTED_PROXIES */
    public static function resolve(string $value): string|array
    {
        $value = trim($value);

        return match (true) {
            $value === '' => [], $value === '*' => '*',
            default => array_values(array_unique(array_merge(...array_map(fn (string $item): array => trim($item) === 'auto' ? [...self::INTERNAL, ...self::CLOUDFLARE] : [trim($item)], explode(',', $value))))),
        };
    }

    /** پیشنهاد نصب‌کننده: اگر درخواست واقعاً از Cloudflare یا شبکه داخلی آمده auto، وگرنه همان CDN دیگر با *. */
    public static function suggest(string $remote): string
    {
        return $remote === '' || IpUtils::checkIp($remote, [...self::INTERNAL, ...self::CLOUDFLARE]) ? 'auto' : '*';
    }
}
