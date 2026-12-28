<?php

declare(strict_types=1);

namespace App\Services\Vpn;

use App\Models\AppAccount;
use App\Models\Service;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** نام کاربری و رمز نرم‌افزار اختصاصی. رمز ورود با هش یک‌طرفه و نسخه قابل نمایش جداگانه رمزنگاری می‌شود. */
final class CredentialService
{
    public function ensure(Service $service): ?AppAccount
    {
        if (! setting('credentials.enabled', true, $service->bot_id)) {
            return null;
        }
        $perUser = setting('credentials.mode', 'service', $service->bot_id) === 'user';
        $account = AppAccount::query()->where('user_id', $service->user_id)->when($perUser, fn ($q) => $q->whereNull('service_id'), fn ($q) => $q->where('service_id', $service->id))->first();
        if ($account !== null) {
            $this->mirror($service);

            return $account;
        }
        if ($perUser) {
            return $this->create($service->user, null);
        }
        // سرور SHADORA: نام کاربری و رمز همان کاربری است که روی پنل ساخته شده
        $login = $this->panelLogin($service);

        return $this->create($service->user, $service, $login !== null && $this->free($login['username'], null) ? $login : null);
    }

    /**
     * اگر سرویس روی SHADORA باشد، نام کاربری و رمز حساب نرم‌افزار را با پنل یکی می‌کند.
     * فقط وقتی حساب موجود است و تغییری لازم است، چیزی نوشته می‌شود.
     */
    public function mirror(Service $service): void
    {
        $account = AppAccount::query()->where('service_id', $service->id)->first();
        $login = $this->panelLogin($service);
        if ($account === null || $login === null || ! $this->free($login['username'], $account->id)) {
            return;
        }
        if ($account->username === $login['username'] && ($account->password_encrypted !== null ? $account->password_encrypted === $login['password'] : Hash::check($login['password'], $account->password))) {
            return;
        }
        $changed = $account->password_encrypted !== $login['password'];
        $account->update(['username' => $login['username'], 'password' => $login['password'], 'password_encrypted' => $this->storable($account->bot_id, $login['password']), 'failed_attempts' => 0, 'locked_until' => null]);
        if ($changed) {
            $this->logoutAll($account);
        }
    }

    public function accountFor(Service $service): ?AppAccount
    {
        return AppAccount::query()->where('user_id', $service->user_id)->where(fn ($q) => $q->where('service_id', $service->id)->orWhereNull('service_id'))->orderByDesc('service_id')->first();
    }

    /** رمز جدید می‌سازد و همه دستگاه‌ها را خارج می‌کند. */
    public function regenerate(AppAccount $account, ?string $password = null): string
    {
        $password ??= $this->password();
        $account->update(['password' => $password, 'password_encrypted' => $this->storable($account->bot_id, $password), 'failed_attempts' => 0, 'locked_until' => null]);
        $this->logoutAll($account);

        return $password;
    }

    public function reveal(AppAccount $account): ?string
    {
        return $account->password_encrypted;
    }

    public function setActive(AppAccount $account, bool $active): void
    {
        $account->update(['is_active' => $active]);
        if (! $active) {
            $this->logoutAll($account);
        }
    }

    public function syncState(Service $service): void
    {
        $account = AppAccount::query()->where('service_id', $service->id)->first();
        if ($account !== null && ! $service->is_active) {
            $this->logoutAll($account);
        }
    }

    public function logoutAll(AppAccount $account): void
    {
        $account->devices()->whereNull('revoked_at')->update(['revoked_at' => now(), 'access_hash' => null, 'refresh_hash' => null, 'previous_refresh_hash' => null]);
    }

    /** @return array{username:string,password:string}|null */
    private function panelLogin(Service $service): ?array
    {
        if ($service->server?->driver !== 'shadora') {
            return null;
        }
        $name = (string) $service->panel_username;
        $password = (string) (($service->secrets ?? [])['password'] ?? '');
        if ($name === '' || strlen($name) > 40 || $password === '') {
            return null;
        }

        return ['username' => $name, 'password' => $password];
    }

    private function free(string $username, ?int $exceptId): bool
    {
        return ! AppAccount::query()->withTrashed()->where('username', $username)->when($exceptId !== null, fn ($q) => $q->where('id', '!=', $exceptId))->exists();
    }

    /** @param array{username:string,password:string}|null $login */
    private function create(User $user, ?Service $service, ?array $login = null): AppAccount
    {
        $password = $login['password'] ?? $this->password();

        return AppAccount::query()->create([
            'bot_id' => $user->bot_id, 'user_id' => $user->id, 'service_id' => $service?->id, 'username' => $login['username'] ?? $this->username($user->bot_id), 'password' => $password, 'password_encrypted' => $this->storable($user->bot_id, $password),
            'max_devices' => max(1, $service?->device_limit ?: (int) setting('credentials.max_devices', 2, $user->bot_id)),
        ]);
    }

    private function username(int $botId): string
    {
        $pattern = (string) setting('credentials.pattern', 'vpn{number}', $botId);
        for ($length = 6; ; $length++) {
            for ($try = 0; $try < 5; $try++) {
                $name = Str::lower(strtr($pattern, ['{number}' => (string) random_int(10 ** ($length - 1), 10 ** $length - 1), '{letters}' => $this->letters($length)]));
                if (! AppAccount::query()->withTrashed()->where('username', $name)->exists()) {
                    return $name;
                }
            }
        }
    }

    private function letters(int $length): string
    {
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= 'abcdefghjkmnpqrstuvwxyz'[random_int(0, 22)];
        }

        return $out;
    }

    /** بدون نویسه‌های شبیه به هم (0 و O، 1 و l) تا تایپ دستی آسان باشد. */
    private function password(): string
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        do {
            $out = '';
            for ($i = 0; $i < 12; $i++) {
                $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (! preg_match('/[a-z]/', $out) || ! preg_match('/[A-Z]/', $out) || ! preg_match('/\d/', $out));

        return $out;
    }

    private function storable(int $botId, string $password): ?string
    {
        return setting('credentials.storage', 'encrypted', $botId) === 'encrypted' ? $password : null;
    }
}
