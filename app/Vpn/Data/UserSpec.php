<?php

declare(strict_types=1);

namespace App\Vpn\Data;

use Carbon\CarbonImmutable;

/** مشخصات کاربری که باید روی پنل ساخته یا به‌روز شود. */
final class UserSpec
{
    /**
     * @param  list<int|string>  $inbounds  شناسه Inbound، گروه یا Squad بسته به نوع پنل
     * @param  array<string,mixed>  $keep  شناسه‌های قبلی (uuid، رمز) تا هنگام انتقال سرور کانفیگ عوض نشود
     */
    public function __construct(
        public readonly string $username,
        public readonly int $volumeBytes = 0,
        public readonly ?CarbonImmutable $expiresAt = null,
        public readonly int $days = 0,
        public readonly bool $onHold = false,
        public readonly int $deviceLimit = 0,
        public readonly array $inbounds = [],
        public readonly bool $enabled = true,
        public readonly ?int $telegramId = null,
        public readonly string $note = '',
        public readonly string $flow = '',
        public readonly array $keep = [],
    ) {}
}
