<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Core\Support\Fa;
use App\Exceptions\ApiException;
use App\Models\Admin;
use App\Models\AppAccount;
use App\Models\AppDevice;
use App\Models\AppLoginLog;
use App\Models\Bot;
use App\Models\RequiredChannel;
use App\Models\User;
use App\Telegram\Pipeline\UserRegistrar;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** ورود به Client API: توکن دسترسی کوتاه‌مدت، توکن تازه‌سازی چرخشی، سقف دستگاه و قفل پس از رمز اشتباه. */
final class ClientAuthService
{
    public const ACCESS_TTL = 3600;

    public const REFRESH_DAYS = 60;

    public const MINI_TTL = 7200;

    private const MAX_FAILURES = 5;

    private const LOCK_MINUTES = 15;

    public function __construct(private readonly UserRegistrar $registrar, private readonly Membership $membership) {}

    /**
     * @param  array{id:string, name:?string, platform:?string, version:?string}  $device
     * @return array<string,mixed>
     */
    public function login(string $username, string $password, array $device, ?int $replace, string $ip, string $agent): array
    {
        $username = Str::lower(trim(Fa::en($username)));
        $account = AppAccount::query()->with('user.bot')->where('username', $username)->first();
        if ($account === null) {
            // زمان پاسخ نباید بگوید این نام وجود دارد یا نه
            Hash::check($password, Cache::rememberForever('app-dummy-hash', fn (): string => Hash::make(Str::random(20))));
            $this->log(null, $username, false, 'unknown', $ip, $agent);
            throw new ApiException('نام کاربری یا رمز درست نیست.', 'bad_credentials', 401);
        }
        if ($account->locked_until?->isFuture()) {
            $this->log($account, $username, false, 'locked', $ip, $agent);
            throw new ApiException('به‌خاطر چند رمز اشتباه، ورود تا '.Fa::digits(max(1, (int) ceil(now()->diffInSeconds($account->locked_until) / 60))).' دقیقه دیگر بسته است.', 'locked', 429);
        }
        if (! Hash::check($password, $account->password)) {
            $this->failed($account);
            $this->log($account, $username, false, 'password', $ip, $agent);
            throw new ApiException('نام کاربری یا رمز درست نیست.', 'bad_credentials', 401);
        }
        if (! $this->usable($account)) {
            $this->log($account, $username, false, 'disabled', $ip, $agent);
            throw new ApiException('ورود با این حساب بسته شده است. از ربات پیگیری کنید.', 'disabled', 403);
        }

        $full = null;
        $tokens = DB::transaction(function () use ($account, $device, $replace, $ip, &$full): ?array {
            // قفل ردیف حساب جلوی این را می‌گیرد که دو ورود همزمان از سقف دستگاه رد شوند
            AppAccount::query()->whereKey($account->id)->lockForUpdate()->first();
            $row = $account->devices()->where('device_id', $device['id'])->first();
            $active = $this->activeDevices($account)->reject(fn (AppDevice $d): bool => $d->device_id === $device['id']);
            if ($replace !== null && ($old = $active->firstWhere('id', $replace)) !== null) {
                $this->revoke($old);
                $active = $active->reject(fn (AppDevice $d): bool => $d->id === $old->id);
            }
            if ($active->count() >= max(1, $account->max_devices)) {
                $full = $active;

                return null;
            }
            $row ??= new AppDevice(['app_account_id' => $account->id, 'device_id' => $device['id']]);
            $row->fill(['name' => $device['name'], 'platform' => $device['platform'], 'app_version' => $device['version'], 'ip' => $ip, 'revoked_at' => null]);
            $account->forceFill(['failed_attempts' => 0, 'locked_until' => null, 'last_login_at' => now()])->saveQuietly();

            return $this->issue($row);
        });
        if ($tokens === null) {
            // بیرون از تراکنش ثبت می‌شود تا با برگشتن آن از بین نرود
            $this->log($account, $username, false, 'devices', $ip, $agent);
            throw new ApiException('این حساب روی '.Fa::digits($full?->count() ?? 0).' دستگاه باز است و جای تازه ندارد. یکی را خارج کنید.', 'device_limit', 409, ['devices' => $full?->map(fn (AppDevice $d): array => self::describe($d))->values()->all() ?? []]);
        }
        $this->log($account, $username, true, null, $ip, $agent);

        return $tokens;
    }

    /**
     * ورود مینی‌اپ با امضای خود تلگرام؛ رمز و ثبت‌نام جدا ندارد.
     *
     * @return array{access_token:string, expires_in:int}
     */
    public function telegram(Bot $bot, string $initData, bool $recheck = false): array
    {
        $data = InitData::verify($initData, (string) $bot->token) ?? throw new ApiException('مینی‌اپ را از داخل ربات باز کنید.', 'bad_init_data', 401);
        $user = $this->registrar->resolve($bot, $data['user'], $data['start']);
        $this->assertAllowed($user, $recheck);
        $expires = now()->getTimestamp() + self::MINI_TTL;

        return ['access_token' => 'pvm_'.Crypt::encryptString($user->id.'|'.$expires), 'expires_in' => self::MINI_TTL];
    }

    /**
     * توکن تازه‌سازی یک‌بار مصرف است. اگر پاسخ در راه گم شده باشد، همان توکن قبلی تا وقتی
     * از توکن دسترسی جدید استفاده نشده دوباره پذیرفته می‌شود و بعد از آن باطل است.
     *
     * @return array<string,mixed>
     */
    public function refresh(string $token): array
    {
        $hash = hash('sha256', $token);
        $result = DB::transaction(function () use ($hash): ?array {
            $device = AppDevice::query()->with('account.user.bot')->whereNull('revoked_at')->where('refresh_expires_at', '>', now())
                ->where(fn ($q) => $q->where('refresh_hash', $hash)->orWhere('previous_refresh_hash', $hash))->lockForUpdate()->first();
            if ($device === null || ! $this->usable($device->account)) {
                return null;
            }

            return $this->issue($device, $hash);
        });

        return $result ?? throw ApiException::unauthenticated();
    }

    public function resolve(string $token, string $ip): ?ClientSession
    {
        if (str_starts_with($token, 'pvm_')) {
            return $this->miniSession(substr($token, 4));
        }
        if (! str_starts_with($token, 'pva_')) {
            return null;
        }
        $device = AppDevice::query()->with('account.user.bot')->where('access_hash', hash('sha256', $token))->whereNull('revoked_at')->where('access_expires_at', '>', now())->first();
        if ($device === null || ! $this->usable($device->account)) {
            return null;
        }
        if ($device->previous_refresh_hash !== null || $device->last_seen_at === null || $device->last_seen_at->lt(now()->subMinute()) || $device->ip !== $ip) {
            // توکن جدید به دست برنامه رسیده است، پس توکن تازه‌سازی قبلی دیگر لازم نیست
            $device->forceFill(['last_seen_at' => now(), 'ip' => $ip, 'previous_refresh_hash' => null])->saveQuietly();
        }

        return new ClientSession($device->account->user, $device->account, $device);
    }

    /**
     * توکن تازه برای همین دستگاه؛ پس از تغییر رمز که همه دستگاه‌ها خارج شده‌اند.
     *
     * @return array<string,mixed>
     */
    public function reissue(AppDevice $device): array
    {
        $device->fill(['revoked_at' => null]);

        return $this->issue($device);
    }

    public function revoke(AppDevice $device): void
    {
        $device->update(['revoked_at' => now(), 'access_hash' => null, 'refresh_hash' => null, 'previous_refresh_hash' => null]);
    }

    /** @return Collection<int, AppDevice> */
    public function activeDevices(AppAccount $account): Collection
    {
        return $account->devices()->whereNull('revoked_at')->where('refresh_expires_at', '>', now())->orderByDesc('last_seen_at')->orderByDesc('id')->get();
    }

    /** @return array<string,mixed> */
    public static function describe(AppDevice $device, ?AppDevice $current = null): array
    {
        return ['id' => $device->id, 'name' => $device->name ?: 'دستگاه بی‌نام', 'platform' => $device->platform, 'app_version' => $device->app_version, 'last_seen_at' => $device->last_seen_at?->toIso8601String(), 'last_seen' => Fa::ago($device->last_seen_at ?? $device->created_at), 'current' => $current !== null && $current->id === $device->id];
    }

    private function miniSession(string $sealed): ?ClientSession
    {
        try {
            [$id, $expires] = array_pad(explode('|', Crypt::decryptString($sealed), 2), 2, '0');
        } catch (DecryptException) {
            return null;
        }
        $user = (int) $expires > now()->getTimestamp() ? User::query()->with('bot')->find((int) $id) : null;

        return $user !== null && $user->is_active && ! $user->bot->trashed() ? new ClientSession($user) : null;
    }

    /** همان دروازه‌های ربات: مسدودی، تعمیرات و عضویت اجباری. */
    private function assertAllowed(User $user, bool $recheck): void
    {
        if (! $user->is_active) {
            throw new ApiException('دسترسی شما بسته شده است.'.($user->block_reason ? ' '.$user->block_reason : ''), 'blocked', 403);
        }
        if (Admin::forTelegram($user->telegram_id, $user->bot_id) !== null) {
            return; // مدیر در زمان تعمیرات هم باید بتواند برنامه را ببیند
        }
        if (! $user->bot->is_active || setting('general.maintenance', false, $user->bot_id)) {
            throw new ApiException('در حال به‌روزرسانی هستیم. چند دقیقه دیگر سر بزنید.', 'maintenance', 503);
        }
        if (setting('bot.captcha', false, $user->bot_id) && $user->captcha_passed_at === null) {
            throw new ApiException('ابتدا در ربات تأیید کنید که ربات نیستید.', 'captcha_required', 403, ['url' => $user->bot->link()]);
        }
        $missing = setting('bot.forced_join', false, $user->bot_id) ? $this->membership->missing($user, $recheck) : [];
        if ($missing !== []) {
            throw new ApiException('برای ادامه، در کانال‌های زیر عضو شوید.', 'join_required', 403, ['channels' => array_map(fn (RequiredChannel $c): array => ['title' => $c->title, 'url' => Membership::link($c)], $missing)]);
        }
        if (setting('bot.phone_required', false, $user->bot_id) && $user->phone_verified_at === null) {
            throw new ApiException('ابتدا شماره تلفن خود را در ربات ثبت کنید.', 'phone_required', 403, ['url' => $user->bot->link()]);
        }
    }

    private function usable(AppAccount $account): bool
    {
        return $account->is_active && $account->user->is_active && ! $account->user->trashed() && ! $account->user->bot->trashed() && $account->user->bot->is_active;
    }

    private function failed(AppAccount $account): void
    {
        $rows = AppAccount::query()->whereKey($account->id)->toBase();
        $rows->increment('failed_attempts'); // در خود دیتابیس، تا درخواست‌های همزمان شمارش را دور نزنند
        (clone $rows)->where('failed_attempts', '>=', self::MAX_FAILURES)->update(['failed_attempts' => 0, 'locked_until' => now()->addMinutes(self::LOCK_MINUTES)]);
    }

    /** @return array<string,mixed> */
    private function issue(AppDevice $device, ?string $previous = null): array
    {
        $access = 'pva_'.Str::random(48);
        $refresh = 'pvr_'.Str::random(56);
        $device->forceFill(['access_hash' => hash('sha256', $access), 'refresh_hash' => hash('sha256', $refresh), 'previous_refresh_hash' => $previous, 'access_expires_at' => now()->addSeconds(self::ACCESS_TTL), 'refresh_expires_at' => now()->addDays(self::REFRESH_DAYS)])->save();

        return ['access_token' => $access, 'refresh_token' => $refresh, 'expires_in' => self::ACCESS_TTL];
    }

    private function log(?AppAccount $account, string $username, bool $success, ?string $reason, string $ip, string $agent): void
    {
        AppLoginLog::query()->create(['app_account_id' => $account?->id, 'username' => Str::limit($username, 57), 'success' => $success, 'reason' => $reason, 'ip' => $ip, 'user_agent' => Str::limit($agent, 190), 'created_at' => now()]);
    }
}
