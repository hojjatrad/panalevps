<?php

declare(strict_types=1);

namespace App\Telegram\Api;

use RuntimeException;

final class TelegramException extends RuntimeException
{
    public function __construct(string $message, int $code, public readonly int $retryAfter = 0)
    {
        parent::__construct($message, $code);
    }

    /** کاربر ربات را بلاک کرده یا حسابش حذف شده است. */
    public function isUnreachable(): bool
    {
        return $this->getCode() === 403 || str_contains($this->getMessage(), 'chat not found') || str_contains($this->getMessage(), 'user is deactivated');
    }

    public function isNotModified(): bool
    {
        return str_contains($this->getMessage(), 'message is not modified');
    }
}
