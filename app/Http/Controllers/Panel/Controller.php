<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Models\Admin;
use App\Models\Bot;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;

abstract class Controller
{
    protected function admin(): Admin
    {
        /** @var Admin */
        return Auth::guard('admin')->user();
    }

    protected function need(string $permission): Admin
    {
        $admin = $this->admin();
        if (! $admin->allowed($permission)) {
            throw new AuthorizationException('به این بخش دسترسی ندارید.');
        }

        return $admin;
    }

    /** بخش‌هایی که روی کل مجموعه اثر دارند برای مدیر محدود به یک ربات بسته‌اند. */
    protected function needWhole(string $permission): Admin
    {
        $admin = $this->need($permission);
        if (! empty($admin->bot_ids)) {
            throw new AuthorizationException('این بخش مربوط به کل مجموعه است و برای حساب شما باز نیست.');
        }

        return $admin;
    }

    /** @return array<int,string> ربات‌هایی که این مدیر می‌بیند */
    protected function bots(): array
    {
        $ids = $this->admin()->bot_ids;

        return Bot::query()->when(! empty($ids), fn ($q) => $q->whereIn('id', (array) $ids))->orderBy('sort')->orderBy('id')->limit(500)->pluck('name', 'id')->all();
    }

    protected function needBot(?int $botId): void
    {
        if (! $this->admin()->canAccessBot($botId)) {
            throw new AuthorizationException('به این ربات دسترسی ندارید.');
        }
    }
}
