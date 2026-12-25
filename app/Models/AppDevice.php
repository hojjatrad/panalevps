<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property-read AppAccount $account
 */
class AppDevice extends BaseModel
{
    protected $hidden = ['access_hash', 'refresh_hash', 'previous_refresh_hash'];

    protected function casts(): array
    {
        return [
            'access_expires_at' => 'datetime',
            'refresh_expires_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<AppAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(AppAccount::class, 'app_account_id');
    }
}
