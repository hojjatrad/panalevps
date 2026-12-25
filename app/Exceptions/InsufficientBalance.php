<?php

declare(strict_types=1);

namespace App\Exceptions;

final class InsufficientBalance extends ShopException
{
    public function __construct(public readonly int $missing)
    {
        parent::__construct('موجودی کیف پول کافی نیست.');
    }
}
