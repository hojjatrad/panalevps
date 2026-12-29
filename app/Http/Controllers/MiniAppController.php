<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Bot;
use Illuminate\Contracts\View\View;

/** پوسته مینی‌اپ. داده کاربر اینجا نیست؛ برنامه با امضای تلگرام وارد Client API می‌شود و همه‌چیز را از آن می‌خواند. */
final class MiniAppController extends Controller
{
    public function __invoke(int $bot): View
    {
        $model = Bot::query()->where('is_active', true)->findOrFail($bot);
        abort_unless((bool) setting('mini.enabled', true, $model->id), 404);
        $brand = (string) setting('general.brand', $model->name, $model->id);

        return view('mini', ['title' => $brand, 'boot' => ['bot' => $model->id, 'brand' => $brand, 'color' => $model->color ?: '#6366f1', 'botUrl' => $model->link(), 'version' => (string) config('platform.version'), 'api' => '/tg-api/v1']]);
    }
}
