<?php

declare(strict_types=1);

namespace App\Payments;

/** نتیجه شروع پرداخت: یا آدرس صفحه پرداخت، یا راهنمای واریز، یا فاکتور داخل تلگرام. */
final class PaymentStart
{
    /**
     * @param  array<string,mixed>  $data
     */
    private function __construct(public readonly string $type, public readonly string $url = '', public readonly array $data = []) {}

    public static function redirect(string $url): self
    {
        return new self('redirect', $url);
    }

    /**
     * بعضی بانک‌ها فقط فرم POST می‌پذیرند؛ صفحه واسط ما فرم را خودکار ارسال می‌کند.
     *
     * @param  array<string,mixed>  $fields
     */
    public static function form(string $url, array $fields): self
    {
        return new self('form', $url, $fields);
    }

    /** @param array<string,mixed> $data */
    public static function card(array $data): self
    {
        return new self('card', '', $data);
    }

    /** @param array<string,mixed> $data address، amount، network، currency */
    public static function crypto(array $data): self
    {
        return new self('crypto', '', $data);
    }

    /** @param array<string,mixed> $data پارامترهای sendInvoice */
    public static function invoice(array $data): self
    {
        return new self('invoice', '', $data);
    }
}
