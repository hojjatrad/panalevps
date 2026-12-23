<?php

declare(strict_types=1);

namespace App\Models;

class ExchangeRate extends BaseModel
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'toman' => 'float',
            'fetched_at' => 'datetime',
        ];
    }
}
