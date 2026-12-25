<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Core\Support\Fa;
use App\Core\Support\Totp;
use App\Models\Admin;
use App\Models\Bot;
use App\Services\ActivityLogger;
use App\Telegram\Api\TelegramClient;
use App\Telegram\Api\TelegramException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;

/** قانون‌های ورود به پنل: محدودیت آی‌پی، ورود دومرحله‌ای و هشدار ورود تازه. */
final class PanelAccess
{
    public function __construct(private readonly ActivityLogger $activity) {}

    /** رمز همیشه بررسی می‌شود، حتی اگر حساب نباشد؛ وگرنه زمان پاسخ، وجود حساب را لو می‌دهد. */
    public function attempt(string $login, string $password): ?Admin
    {
        $admin = Admin::query()->with('role')->where('email', mb_strtolower(trim($login)))->first();
        $valid = Hash::check($password, $admin->password ?? '$2y$12$C6UzMDM.H6dfI/f/IKcEeO7ZBwYyI9ljC5fIYjY0HkFYyVnPcSx9W');

        return $valid && $admin !== null && $admin->is_active && ($admin->role->is_active ?? false) ? $admin : null;
    }

    public function ipAllowed(?Admin $admin, ?string $ip): bool
    {
        foreach ([(array) setting('security.panel_ips', []), $admin->allowed_ips ?? []] as $list) {
            $list = array_values(array_filter(array_map(trim(...), array_map(strval(...), $list))));
            if ($list !== [] && ! IpUtils::checkIp((string) $ip, $list)) {
                return false;
            }
        }

        return true;
    }

    public function needsCode(Admin $admin): bool
    {
        return $admin->two_factor_at !== null && $admin->two_factor_secret !== null;
    }

    public function mustEnableTwoFactor(Admin $admin): bool
    {
        return (bool) setting('security.force_2fa', false) && ! $this->needsCode($admin);
    }

    /** کد برنامه یا کد بازیابی؛ هر کد بازیابی فقط یک بار کار می‌کند. */
    public function verifyCode(Admin $admin, string $code): bool
    {
        $code = trim(Fa::en($code));
        $counter = Totp::verify((string) $admin->two_factor_secret, $code, 1, (int) $admin->two_factor_counter);
        if ($counter !== null) {
            // به‌روزرسانی شرطی: دو درخواست همزمان با یک کد، فقط یک بار پذیرفته می‌شوند
            return Admin::query()->whereKey($admin->id)->where('two_factor_counter', '<', $counter)->toBase()->update(['two_factor_counter' => $counter]) === 1;
        }
        $clean = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $code));
        foreach ($admin->two_factor_recovery ?? [] as $i => $hash) {
            if (strlen($clean) === 10 && hash_equals((string) $hash, hash('sha256', $clean))) {
                $left = $admin->two_factor_recovery;
                unset($left[$i]);
                $admin->forceFill(['two_factor_recovery' => array_values($left)])->saveQuietly();

                return true;
            }
        }

        return false;
    }

    /** @return list<string> کدهای تازه؛ فقط همین یک بار نمایش داده می‌شوند و هش آن‌ها ذخیره می‌شود */
    public function recoveryCodes(Admin $admin): array
    {
        $codes = array_map(fn (): string => Str::lower(Str::random(5)).'-'.Str::lower(Str::random(5)), range(1, 8));
        $admin->forceFill(['two_factor_recovery' => array_map(fn (string $c): string => hash('sha256', str_replace('-', '', $c)), $codes)])->saveQuietly();

        return $codes;
    }

    public function login(Request $request, Admin $admin, bool $remember, string $method): void
    {
        $newIp = $admin->last_login_ip !== null && $admin->last_login_ip !== $request->ip();
        Auth::guard('admin')->login($admin, $remember);
        $request->session()->regenerate();
        $request->session()->forget('login');
        $admin->forceFill(['last_login_at' => now(), 'last_login_ip' => $request->ip()])->saveQuietly();
        $this->activity->actingAs('admin', $admin->id, $admin->name);
        $this->activity->write('login', $admin, null, ['method' => $method, 'agent' => Str::limit((string) $request->userAgent(), 180)]);
        if ($newIp) {
            $this->warn($admin, (string) $request->ip());
        }
    }

    /** ورود از آی‌پی تازه به خود مدیر در تلگرام خبر داده می‌شود. */
    private function warn(Admin $admin, string $ip): void
    {
        $bot = $admin->telegram_id !== null ? Bot::query()->where('is_active', true)->when(! empty($admin->bot_ids), fn ($q) => $q->whereIn('id', (array) $admin->bot_ids))->orderBy('id')->first() : null;
        if ($bot === null) {
            return;
        }
        dispatch(function () use ($bot, $admin, $ip): void {
            try {
                TelegramClient::for($bot)->message((int) $admin->telegram_id, "🔐 ورود به پنل از آی‌پی تازه\n<code>".e($ip)."</code>\n\nاگر شما نبودید، رمز پنل را همین حالا عوض کنید.");
            } catch (TelegramException $e) {
                $e->isUnreachable() || report($e);
            }
        })->afterResponse();
    }
}
