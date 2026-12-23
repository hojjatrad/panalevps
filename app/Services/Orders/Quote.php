<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Models\Coupon;

/** نتیجه محاسبه قیمت، تومان. */
final class Quote
{
    /** @param list<array{label:string,amount:int}> $lines */
    public function __construct(public readonly int $subtotal, public readonly int $discount, public readonly int $total, public readonly array $lines, public readonly ?Coupon $coupon = null, public readonly int $cost = 0) {}
}
