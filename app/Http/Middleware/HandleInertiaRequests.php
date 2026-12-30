<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Admin;
use App\Panel\Guide;
use App\Panel\Navigation;
use Illuminate\Http\Request;
use Inertia\Middleware;

final class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'panel';

    /** @return array<string,mixed> */
    public function share(Request $request): array
    {
        $admin = $request->user('admin');
        $logo = (string) setting('appearance.logo', '');

        return [
            ...parent::share($request),
            'app' => ['brand' => (string) setting('general.brand', 'پنل فروش'), 'color' => (string) setting('appearance.primary', '#6366f1'), 'logo' => str_starts_with($logo, 'uploads/') ? '/media/'.substr($logo, 8) : null, 'version' => config('platform.version'), 'base' => '/'.config('platform.panel_path')],
            'auth' => fn (): ?array => $admin instanceof Admin ? ['id' => $admin->id, 'name' => $admin->name, 'role' => $admin->role?->name, 'super' => $admin->isSuper(), 'limited' => ! empty($admin->bot_ids), 'theme' => $admin->preferences['theme'] ?? 'auto', 'sidebar' => $admin->preferences['sidebar'] ?? true] : null,
            'nav' => fn (): array => $admin instanceof Admin ? app(Navigation::class)->for($admin) : [],
            // خلاصه‌ی راهنما برای تور آموزشی و دکمه‌ی «راهنمای این بخش»
            'guide' => fn (): array => $admin instanceof Admin ? Guide::briefFor($admin) : [],
            'badges' => fn (): array => $admin instanceof Admin ? app(Navigation::class)->badges($admin) : [],
            // کلید API و رمز وب‌هوک فقط همین یک بار نمایش داده می‌شوند
            'flash' => fn (): array => array_filter(['message' => $request->session()->get('message'), 'error' => $request->session()->get('error'), 'result' => $request->session()->get('result'), 'copy' => $request->session()->get('copy'), 'dependency' => $request->session()->get('dependency')]),
        ];
    }
}
