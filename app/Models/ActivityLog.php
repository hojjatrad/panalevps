<?php

declare(strict_types=1);

namespace App\Models;

class ActivityLog extends BaseModel
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
            'created_at' => 'datetime',
        ];
    }
}
