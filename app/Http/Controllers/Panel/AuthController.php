<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Models\Admin;
use App\Services\ActivityLogger;
use App\Services\Security\PanelAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class AuthController
{
    public function __construct(private readonly PanelAccess $access) {}

    public function show(): Response
    {
        return Inertia::render('Auth/Login', ['message' => Session::get('login_message')]);
    }

    public function login(Request $request, ActivityLogger $activity): RedirectResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'max:120'], 'password' => ['required', 'string', 'max:200'], 'remember' => ['boolean']]);
        $admin = $this->access->attempt($data['email'], $data['password']);
        if ($admin === null) {
            $activity->write('login_failed', null, null, ['login' => Str::limit($data['email'], 60)]);
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        return $this->enter($request, $admin, (bool) ($data['remember'] ?? false), 'password');
    }

    /** ورود یک‌بارمصرف از دکمه داخل ربات. */
    public function telegram(Request $request): RedirectResponse
    {
        $nonce = (string) $request->query('nonce');
        // امضا روی مسیر نسبی است؛ هر لینک هم فقط یک بار کار می‌کند
        if (! $request->hasValidSignature(false) || $nonce === '' || ! Cache::add('panel-nonce:'.$nonce, 1, 900)) {
            return redirect()->route('panel.login')->with('login_message', 'این لینک ورود منقضی یا قبلاً استفاده شده است. از ربات لینک تازه بگیرید.');
        }
        $admin = Admin::query()->with('role')->active()->find((int) $request->query('admin'));
        if ($admin === null || ! ($admin->role->is_active ?? false)) {
            return redirect()->route('panel.login')->with('login_message', 'این حساب مدیریت فعال نیست.');
        }
        if (($admin->role->slug ?? null) === 'reseller') {
            return redirect()->route('panel.login')->with('login_message', 'نمایندگان فقط با نام کاربری و رمز خود وارد پنل می‌شوند. رمز را از داخل ربات، بخش «ورود به پنل» بگیرید.');
        }

        return $this->enter($request, $admin, false, 'telegram');
    }

    private function enter(Request $request, Admin $admin, bool $remember, string $method): RedirectResponse
    {
        if (! $this->access->ipAllowed($admin, $request->ip())) {
            throw ValidationException::withMessages(['email' => 'ورود از این آی‌پی ('.$request->ip().') مجاز نیست.']);
        }
        if ($this->access->needsCode($admin)) {
            $request->session()->regenerate();
            $request->session()->put('login', ['id' => $admin->id, 'remember' => $remember, 'method' => $method, 'at' => time()]);

            return redirect()->route('panel.challenge');
        }
        $this->access->login($request, $admin, $remember, $method);

        return redirect()->intended(route('panel.home'));
    }

    public function challenge(Request $request): Response|RedirectResponse
    {
        return $this->pending($request) !== null ? Inertia::render('Auth/Challenge') : redirect()->route('panel.login');
    }

    public function verify(Request $request): RedirectResponse
    {
        $admin = $this->pending($request);
        if ($admin === null) {
            return redirect()->route('panel.login')->with('login_message', 'زمان ورود تمام شد. دوباره وارد شوید.');
        }
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        $key = '2fa:'.$admin->id;
        if (RateLimiter::tooManyAttempts($key, 6)) {
            throw ValidationException::withMessages(['code' => __('auth.throttle', ['seconds' => RateLimiter::availableIn($key)])]);
        }
        if (! $this->access->verifyCode($admin, $data['code'])) {
            RateLimiter::hit($key, 300);
            throw ValidationException::withMessages(['code' => 'کد درست نیست یا قبلاً استفاده شده است.']);
        }
        RateLimiter::clear($key);
        $pending = $request->session()->get('login');
        $this->access->login($request, $admin, (bool) $pending['remember'], (string) $pending['method']);

        return redirect()->intended(route('panel.home'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::guard('admin')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('panel.login');
    }

    private function pending(Request $request): ?Admin
    {
        $login = $request->session()->get('login');
        if (! is_array($login) || time() - (int) $login['at'] > 300) {
            return null;
        }

        return Admin::query()->with('role')->active()->find((int) $login['id']);
    }
}
