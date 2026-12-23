<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Admin;
use App\Services\Security\PanelAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** در هر درخواست پنل دوباره بررسی می‌شود؛ مدیری که خاموش شده یا آی‌پی‌اش مجاز نیست، همان لحظه بیرون می‌رود. */
final class PanelAuth
{
    public function __construct(private readonly PanelAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        $admin = Auth::guard('admin')->user();
        if (! $admin instanceof Admin) {
            return $request->expectsJson() ? response()->json(['message' => 'ابتدا وارد شوید.'], 401) : redirect()->guest(route('panel.login'));
        }
        $admin->loadMissing('role');
        if (! $admin->is_active || ! ($admin->role->is_active ?? false) || ! $this->access->ipAllowed($admin, $request->ip())) {
            Auth::guard('admin')->logout();
            $request->session()->invalidate();

            return redirect()->route('panel.login')->with('login_message', 'دسترسی این حساب بسته شده است.');
        }
        if ($this->access->mustEnableTwoFactor($admin) && ! $request->routeIs('panel.profile*', 'panel.logout')) {
            return redirect()->route('panel.profile')->with('error', 'برای ادامه، ورود دومرحله‌ای را فعال کنید.');
        }

        return $next($request);
    }
}
