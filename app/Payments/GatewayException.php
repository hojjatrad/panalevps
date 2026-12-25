<?php

declare(strict_types=1);

namespace App\Payments;

use RuntimeException;

/** خطای درگاه؛ پیام آن برای نمایش به کاربر امن است و جزئیات فنی جدا لاگ می‌شود. */
final class GatewayException extends RuntimeException
{
    public function __construct(string $message, public readonly string $detail = '')
    {
        parent::__construct($message);
    }
}
