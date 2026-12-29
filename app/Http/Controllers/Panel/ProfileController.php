<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Core\Support\Jalali;
use App\Core\Support\Totp;
use App\Exceptions\ShopException;
use App\Models\ActivityLog;
use App\Services\ActivityLogger;
use App\Services\Media\QrRenderer;
use App\Services\Security\PanelAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class ProfileController extends Controller
{
    public function __construct(private readonly PanelAccess $access, private readonly ActivityLogger $activity) {}

    public function show(Request $request, QrRenderer $qr): Response
    {
        $admin = $this->admin();
        $setup = null;
        if ($admin->two_factor_at === null) {
            // کلید تازه تا تأیید اولین کد فقط در نشست می‌ماند
            $secret = $request->session()->get('2fa_setup') ?? Totp::secret();
            $request->session()->put('2fa_setup', $secret);
            $setup = ['secret' => $secret, 'qr' => base64_encode((string) $qr->png(Totp::uri($secret, $admin->email, (string) setting('general.brand', 'VPN Panel')), 6, 2))];
        }

        return Inertia::render('Profile/Index', [
            'admin' => ['name' => $admin->name, 'email' => $admin->email, 'telegram_id' => $admin->telegram_id, 'role' => $admin->role?->name, 'two_factor' => $admin->two_factor_at !== null, 'recovery_left' => count($admin->two_factor_recovery ?? [])],
            'setup' => $setup, 'recovery' => $request->session()->get('recovery'), 'forced' => $this->access->mustEnableTwoFactor($admin),
            'logins' => ActivityLog::query()->where('actor_type', 'admin')->where('actor_id', $admin->id)->where('action', 'login')->latest('id')->limit(10)->get()->map(fn (ActivityLog $l): array => ['date' => Jalali::format($l->created_at), 'ip' => $l->ip, 'method' => ($l->after['method'] ?? '') === 'telegram' ? 'تلگرام' : 'رمز', 'agent' => $l->after['agent'] ?? ''])->all(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $admin = $this->admin();
        $data = $request->validate(['name' => ['required', 'string', 'max:80'], 'email' => ['required', 'string', 'max:120', Rule::unique('admins', 'email')->ignore($admin->id)], 'telegram_id' => ['nullable', 'integer', 'min:1'], 'current' => ['required_with:telegram_changed', 'nullable', 'string']], [], ['name' => 'نام', 'email' => 'نام کاربری', 'telegram_id' => 'آیدی تلگرام']);
        // آیدی تلگرام راه ورود به پنل است؛ عوض کردنش رمز فعلی می‌خواهد
        if ((int) ($data['telegram_id'] ?? 0) !== (int) $admin->telegram_id || mb_strtolower($data['email']) !== $admin->email) {
            $request->validate(['current' => ['required', 'current_password:admin']], [], ['current' => 'رمز فعلی']);
        }
        $admin->update(['name' => $data['name'], 'email' => mb_strtolower($data['email']), 'telegram_id' => $data['telegram_id'] ?? null]);

        return back()->with('message', 'مشخصات ذخیره شد.');
    }

    public function password(Request $request): RedirectResponse
    {
        $data = $request->validate(['current' => ['required', 'current_password:admin'], 'password' => ['required', 'confirmed', Password::min(10)->letters()->numbers()]], [], ['current' => 'رمز فعلی', 'password' => 'رمز تازه']);
        $admin = $this->admin();
        // رمز نماینده قابل‌نمایش در ربات است، پس با هر تغییر همان‌جا هم ذخیره می‌شود
        $isReseller = \App\Models\Reseller::query()->where('admin_id', $admin->id)->exists();
        $admin->forceFill(['password' => $data['password'], 'remember_token' => null, 'panel_password' => $isReseller ? $data['password'] : null])->save();
        // نشست‌های دستگاه‌های دیگر با رمز قبلی از کار می‌افتند
        Auth::guard('admin')->logoutOtherDevices($data['password']);
        $this->activity->write('password_changed', $admin);

        return back()->with('message', 'رمز عوض شد و بقیه دستگاه‌ها خارج شدند.');
    }

    public function enable(Request $request): RedirectResponse
    {
        $admin = $this->admin();
        $secret = (string) $request->session()->get('2fa_setup');
        $code = (string) $request->validate(['code' => ['required', 'string', 'max:10']], [], ['code' => 'کد'])['code'];
        $counter = Totp::verify($secret, $code);
        if ($secret === '' || $counter === null) {
            throw ValidationException::withMessages(['code' => 'کد درست نیست. ساعت گوشی باید روی تنظیم خودکار باشد.']);
        }
        $admin->forceFill(['two_factor_secret' => $secret, 'two_factor_at' => now(), 'two_factor_counter' => $counter])->saveQuietly();
        $request->session()->forget('2fa_setup');
        $this->activity->write('2fa_enabled', $admin);

        return back()->with(['message' => 'ورود دومرحله‌ای فعال شد. کدهای بازیابی را جای امنی نگه دارید.', 'recovery' => $this->access->recoveryCodes($admin)]);
    }

    public function recovery(Request $request): RedirectResponse
    {
        $request->validate(['current' => ['required', 'current_password:admin']], [], ['current' => 'رمز فعلی']);

        return back()->with(['message' => 'کدهای تازه ساخته شد و قبلی‌ها باطل شدند.', 'recovery' => $this->access->recoveryCodes($this->admin())]);
    }

    public function disable(Request $request): RedirectResponse
    {
        $request->validate(['current' => ['required', 'current_password:admin']], [], ['current' => 'رمز فعلی']);
        if (setting('security.force_2fa', false)) {
            throw new ShopException('مدیر کل، ورود دومرحله‌ای را برای همه اجباری کرده است.');
        }
        $this->admin()->forceFill(['two_factor_secret' => null, 'two_factor_recovery' => null, 'two_factor_at' => null, 'two_factor_counter' => 0])->saveQuietly();
        $this->activity->write('2fa_disabled', $this->admin());

        return back()->with('message', 'ورود دومرحله‌ای خاموش شد.');
    }
}
