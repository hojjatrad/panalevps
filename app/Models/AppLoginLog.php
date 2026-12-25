<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppLoginLog extends BaseModel
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'success' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<AppAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(AppAccount::class, 'app_account_id');
    }
}
