<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Services\ActivityLogger;
use Illuminate\Database\Eloquent\Model;

/** ثبت خودکار تاریخچه تغییرات. فقط کارهای انسانی (مدیر یا نماینده) ثبت می‌شود تا لاگ با همگام‌سازی‌ها شلوغ نشود. */
trait Auditable
{
    public static function bootAuditable(): void
    {
        static::created(fn (Model $m) => app(ActivityLogger::class)->model('created', $m));
        static::updated(fn (Model $m) => app(ActivityLogger::class)->model('updated', $m));
        static::deleted(fn (Model $m) => app(ActivityLogger::class)->model(method_exists($m, 'isForceDeleting') && ! $m->isForceDeleting() ? 'trashed' : 'deleted', $m));
        if (method_exists(static::class, 'restored')) {
            static::restored(fn (Model $m) => app(ActivityLogger::class)->model('restored', $m));
        }
    }

    /** @return list<string> ستون‌هایی که مقدارشان نباید در تاریخچه بیاید */
    public function auditHidden(): array
    {
        return [...array_values($this->getHidden()), 'updated_at', 'created_at', 'remember_token', 'state', 'last_seen_at'];
    }

    public function auditLabel(): string
    {
        foreach (['name', 'title', 'code', 'text', 'number', 'subject', 'question', 'username'] as $key) {
            if (! empty($this->getAttributes()[$key])) {
                return (string) $this->getAttributes()[$key];
            }
        }

        return '#'.$this->getKey();
    }
}
