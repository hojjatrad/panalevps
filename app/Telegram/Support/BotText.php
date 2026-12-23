<?php

declare(strict_types=1);

namespace App\Telegram\Support;

use App\Models\BotText as TextModel;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;
use Throwable;

/** متن‌های ربات با اولویت: ویرایش همان ربات ← ویرایش سراسری ← فایل زبان. */
final class BotText
{
    private int $botId = 0;

    /** @var list<string> */
    private array $paths = [];

    /** @var array<string, array<string,string>> */
    private array $defaults = [];

    /** @var array<string, array<string,string>> */
    private array $overrides = [];

    public function __construct()
    {
        $this->paths[] = lang_path();
    }

    public function addPath(string $path): void
    {
        $this->paths[] = $path;
        $this->defaults = [];
    }

    public function useBot(int $botId): void
    {
        $this->botId = $botId;
    }

    /** @param array<string,mixed> $vars */
    public function get(string $key, array $vars = []): string
    {
        $locale = app()->getLocale();
        $text = $this->overrides($this->botId, $locale)[$key] ?? $this->overrides(0, $locale)[$key]
            ?? $this->defaults($locale)[$key] ?? $this->defaults('fa')[$key] ?? $key;
        if ($vars === []) {
            return $text;
        }
        $replace = [];
        foreach ($vars as $name => $value) {
            $replace['{'.$name.'}'] = $value instanceof HtmlString ? $value->toHtml() : e((string) $value, false);
        }

        // متغیر خالی (مثل محصول بدون توضیح) چند خط خالی پشت سر هم نمی‌گذارد
        return (string) preg_replace("/\n{3,}/", "\n\n", strtr($text, $replace));
    }

    /** @return array<string,string> */
    public function defaults(string $locale): array
    {
        if (! isset($this->defaults[$locale])) {
            $all = [];
            foreach ($this->paths as $path) {
                $file = "{$path}/{$locale}/bot.php";
                if (is_file($file)) {
                    $all = array_merge($all, Arr::dot(require $file));
                }
            }
            $this->defaults[$locale] = array_filter($all, 'is_string');
        }

        return $this->defaults[$locale];
    }

    public function flush(int $botId, string $locale): void
    {
        unset($this->overrides["{$botId}:{$locale}"]);
        Cache::forget("bot_texts:{$botId}:{$locale}");
    }

    /** @return array<string,string> */
    private function overrides(int $botId, string $locale): array
    {
        try {
            return $this->overrides["{$botId}:{$locale}"] ??= Cache::rememberForever("bot_texts:{$botId}:{$locale}", fn (): array => TextModel::query()->where(['bot_id' => $botId, 'locale' => $locale])->pluck('value', 'key')->all());
        } catch (Throwable) {
            return [];
        }
    }
}
