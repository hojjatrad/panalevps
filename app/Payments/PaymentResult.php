<?php

declare(strict_types=1);

namespace App\Payments;

final class PaymentResult
{
    private function __construct(public readonly string $status, public readonly ?string $reference = null, public readonly ?string $txid = null, public readonly string $message = '', public readonly ?string $card = null) {}

    public static function paid(?string $reference = null, ?string $txid = null, ?string $card = null): self
    {
        return new self('paid', $reference, $txid, '', $card);
    }

    public static function pending(string $message = 'پرداخت هنوز تأیید نشده است.'): self
    {
        return new self('pending', null, null, $message);
    }

    /** پول دیده شده ولی با فاکتور یکی نیست؛ تصمیم با مدیر است. */
    public static function review(string $message): self
    {
        return new self('review', null, null, $message);
    }

    public static function failed(string $message = 'پرداخت انجام نشد.'): self
    {
        return new self('failed', null, null, $message);
    }
}
