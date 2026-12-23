<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

abstract class BaseModel extends Model
{
    /** ورودی‌ها در Resource و FormRequest اعتبارسنجی می‌شوند و هیچ‌جا request()->all() ذخیره نمی‌شود. */
    protected $guarded = [];
}
