<?php

declare(strict_types=1);

namespace App\Exceptions;

/** خطای API با کد ثابت انگلیسی تا برنامه مقصد بتواند بر اساس آن تصمیم بگیرد؛ متن برای کاربر است. */
final class ApiException extends ShopException
{
    /** @param array<string,mixed> $extra */
    public function __construct(string $message, public readonly string $error, public readonly int $status = 422, public readonly array $extra = [])
    {
        parent::__construct($message);
    }

    public static function notFound(string $what = 'این مورد'): self
    {
        return new self($what.' پیدا نشد.', 'not_found', 404);
    }

    public static function unauthenticated(string $message = 'نشست شما تمام شده است؛ دوباره وارد شوید.'): self
    {
        return new self($message, 'unauthenticated', 401);
    }
}
