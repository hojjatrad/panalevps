<?php

declare(strict_types=1);

namespace App\Vpn\Data;

use Carbon\CarbonImmutable;

/** کاربر خوانده‌شده از پنل، با قالب یکسان برای همه درایورها. */
final class PanelUser
{
    /**
     * @param  string  $status  active، on_hold، limited، expired یا disabled
     * @param  list<string>  $links
     * @param  array<string,mixed>  $meta
     */
    public function __construct(
        public readonly string $id,
        public readonly string $username,
        public readonly string $status = 'active',
        public readonly int $usedBytes = 0,
        public readonly int $volumeBytes = 0,
        public readonly ?CarbonImmutable $expiresAt = null,
        public readonly ?string $subscriptionUrl = null,
        public readonly array $links = [],
        public readonly ?CarbonImmutable $onlineAt = null,
        public readonly array $meta = [],
    ) {}
}
