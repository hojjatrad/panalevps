<?php

declare(strict_types=1);

namespace App\Core\Settings;

use App\Models\Bot;
use App\Models\Setting;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/** خواندن و نوشتن تنظیمات با ارث‌بری: مقدار ربات ← مقدار سراسری ← پیش‌فرض تعریف‌شده. */
final class Settings
{
    /** @var array<int, array<string, mixed>> */
    private array $loaded = [];

    /** @var array<int, ?string> */
    private array $labels = [];

    private ?int $currentBot = null;

    public function __construct(private readonly SettingsSchema $schema) {}

    /** ربات جاری را مشخص می‌کند تا setting() بدون پاس دادن شناسه، مقدار همان ربات را بدهد. */
    public function useBot(?int $botId): void
    {
        $this->currentBot = $botId;
    }

    public function currentBot(): ?int
    {
        return $this->currentBot;
    }

    public function get(string $key, mixed $default = null, ?int $botId = null): mixed
    {
        foreach (array_filter([$botId ?? $this->currentBot]) as $scope) {
            $values = $this->load($scope);
            if (array_key_exists($key, $values)) {
                return $values[$key];
            }
            if (in_array($key, SettingsSchema::IDENTITY, true) && ($name = $this->whiteLabel($scope)) !== null) {
                return $key === 'general.brand' ? $name : $default;
            }
        }
        $global = $this->load(0);

        return $global[$key] ?? $this->schema->field($key)?->getDefault() ?? $default;
    }

    /** مقدار مجموعه اصلی، بدون توجه به ربات جاری. هزینه عمده نماینده با این مقدار حساب می‌شود، نه با تنظیمی که خودش عوض کرده است. */
    public function global(string $key, mixed $default = null): mixed
    {
        return $this->load(0)[$key] ?? $this->schema->field($key)?->getDefault() ?? $default;
    }

    public function set(string $key, mixed $value, int $botId = 0): void
    {
        $secret = $this->schema->field($key)?->type === 'secret';
        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        Setting::query()->updateOrCreate(['bot_id' => $botId, 'key' => $key], ['value' => $secret ? Crypt::encryptString($encoded) : $encoded, 'is_encrypted' => $secret]);
        $this->flush($botId);
    }

    public function forget(string $key, int $botId = 0): void
    {
        Setting::query()->where(['bot_id' => $botId, 'key' => $key])->delete();
        $this->flush($botId);
    }

    /** @return array<string,mixed> فقط مقدارهای ذخیره‌شده همین محدوده، بدون ارث‌بری */
    public function stored(int $botId = 0): array
    {
        return $this->load($botId);
    }

    public function flush(int $botId = 0): void
    {
        unset($this->loaded[$botId], $this->labels[$botId]);
        Cache::forget("settings:{$botId}");
    }

    /** نام ربات اگر مال نماینده باشد، وگرنه null */
    private function whiteLabel(int $botId): ?string
    {
        if (! array_key_exists($botId, $this->labels)) {
            $bot = Bot::query()->withTrashed()->find($botId, ['id', 'type', 'name', 'reseller_id']);
            $this->labels[$botId] = $bot !== null && $bot->isReseller() ? $bot->name : null;
        }

        return $this->labels[$botId];
    }

    /** @return array<string,mixed> */
    private function load(int $scope): array
    {
        if (isset($this->loaded[$scope])) {
            return $this->loaded[$scope];
        }
        try {
            /** @var array<string,array{0:?string,1:bool}> $raw */
            $raw = Cache::rememberForever("settings:{$scope}", fn (): array => Setting::query()->where('bot_id', $scope)->get()
                ->mapWithKeys(fn (Setting $s): array => [$s->key => [$s->value, $s->is_encrypted]])->all());
        } catch (Throwable) {
            return []; // پیش از نصب، جدول وجود ندارد
        }
        $values = [];
        foreach ($raw as $key => [$value, $encrypted]) {
            try {
                // مقدار محرمانه رمزنگاری‌شده در کش می‌ماند و فقط در حافظه همین درخواست باز می‌شود
                $values[$key] = json_decode($encrypted ? Crypt::decryptString((string) $value) : (string) $value, true);
            } catch (DecryptException) {
                $values[$key] = null;
            }
        }

        return $this->loaded[$scope] = $values;
    }
}
