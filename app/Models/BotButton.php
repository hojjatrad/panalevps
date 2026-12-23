<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\Auditable;
use App\Models\Concerns\BelongsToBot;
use App\Models\Concerns\HasActiveState;
use App\Telegram\Pipeline\MenuService;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class BotButton extends BaseModel
{
    use Auditable, BelongsToBot, HasActiveState, SoftDeletes;

    /** مقدار پیش‌فرض ستون‌ها؛ تا مدل تازه‌ساخته هم مثل ردیف دیتابیس رفتار کند. */
    protected $attributes = ['keyboard' => 'inline', 'action' => 'system', 'row' => 0, 'sort' => 0, 'is_system' => false, 'is_active' => true];

    public const ACTIONS = ['system' => 'بخش ربات', 'submenu' => 'باز کردن زیرمنو', 'text' => 'نمایش متن', 'photo' => 'نمایش عکس', 'video' => 'نمایش ویدیو', 'file' => 'ارسال فایل', 'url' => 'باز کردن لینک', 'webapp' => 'باز کردن مینی‌اپ'];

    public const STYLES = ['primary' => 'آبی', 'success' => 'سبز', 'danger' => 'قرمز'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'conditions' => 'array', 'is_system' => 'boolean', 'is_active' => 'boolean', 'active_from' => 'datetime', 'active_until' => 'datetime', 'row' => 'integer', 'sort' => 'integer'];
    }

    protected static function booted(): void
    {
        static::saved(fn () => MenuService::flush());
        static::deleted(fn () => MenuService::flush());
    }

    /** @return BelongsTo<BotButton, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<BotButton, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('row')->orderBy('sort');
    }

    public function caption(): string
    {
        return trim(($this->emoji ? $this->emoji.' ' : '').$this->text);
    }
}
