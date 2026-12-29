<?php

declare(strict_types=1);

namespace App\Telegram\Pipeline;

use App\Core\Support\Fa;
use App\Enums\ServiceStatus;
use App\Models\BotButton;
use App\Models\Campaign;
use App\Models\User;
use App\Services\Orders\PricingService;
use App\Telegram\BotRouter;
use App\Telegram\Ctx;
use App\Telegram\Support\Btn;
use App\Telegram\Support\Screen;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/** منوهای قابل ویرایش ربات: دکمه‌ها، زیرمنوها، شرط نمایش و اجرای دکمه. */
final class MenuService
{
    public function __construct(private readonly BotRouter $router, private readonly PricingService $pricing) {}

    public function home(Ctx $ctx, ?string $notice = null): void
    {
        $reply = $this->visible($ctx, null, 'reply');
        $text = ($notice !== null ? $notice."\n\n" : '').bt('start.menu', [
            'name' => $ctx->user->first_name ?: $ctx->user->displayName(), 'brand' => setting('general.brand', $ctx->bot->name), 'balance' => Fa::money($ctx->user->balance),
            'services' => Fa::digits($ctx->user->services()->whereIn('status', [ServiceStatus::Active, ServiceStatus::OnHold])->count()),
        ]);
        // کیبورد پایین صفحه فقط با استارت فرستاده می‌شود تا هر بار پیام اضافه نیاید
        if ($reply->isNotEmpty() && ! $ctx->isCallback()) {
            $ctx->say(Screen::make(bt('start.welcome', ['name' => $ctx->user->first_name ?: '', 'brand' => setting('general.brand', $ctx->bot->name)]))->markup($this->replyKeyboard($reply)));
        }
        $inline = $this->visible($ctx, null, 'inline');
        if ($inline->isEmpty() && $reply->isNotEmpty() && ! $ctx->isCallback()) {
            return;
        }
        $screen = Screen::make($text);
        $this->fill($screen, $inline, $ctx->bot->id);
        if ($ctx->admin() !== null) {
            $screen->row(Btn::cb(bt('admin.open'), 'a'));
        }
        $ctx->show($screen);
    }

    /** اجرای دکمه‌ای که مدیر ساخته است. */
    public function open(Ctx $ctx, BotButton $button): void
    {
        if (! $this->allowed($ctx, $button)) {
            $ctx->toast(bt('common.expired_button'), true);

            return;
        }
        $payload = $button->payload ?? [];
        $back = $button->parent_id !== null ? 'b:'.$button->parent_id : 'menu';
        if ($button->action === 'system') {
            $action = $this->router->actions()[(string) ($payload['section'] ?? $button->key)] ?? null;
            if ($action === null) {
                $ctx->toast(bt('common.expired_button'), true);

                return;
            }
            $parts = explode(':', $action['callback']);
            $route = $this->router->findCallback((string) array_shift($parts));
            $ctx->args = $parts;
            $route !== null && app($route[0])->{$route[1]}($ctx);

            return;
        }
        $body = strtr((string) ($payload['text'] ?? ''), ['{name}' => e($ctx->user->first_name ?? ''), '{balance}' => Fa::money($ctx->user->balance), '{id}' => (string) $ctx->user->telegram_id, '{brand}' => e((string) setting('general.brand', ''))]);
        $screen = Screen::make($body !== '' ? $body : '<b>'.e($button->caption()).'</b>');
        $this->fill($screen, $this->visible($ctx, $button->id, 'inline'), $ctx->bot->id);
        if (! empty($payload['url'])) {
            $screen->row(Btn::url((string) ($payload['url_text'] ?? '') ?: bt('common.open_link'), (string) $payload['url']));
        }
        $screen->back($back);
        $type = ['photo' => 'photo', 'video' => 'video', 'file' => 'document'][$button->action] ?? null;
        $ctx->show($type !== null ? $screen->media($type, (string) ($payload['media'] ?? '')) : $screen);
    }

    public function openById(Ctx $ctx): void
    {
        $button = BotButton::query()->active()->forBot($ctx->bot->id)->find($ctx->arg(0));
        $button === null ? $this->home($ctx) : $this->open($ctx, $button);
    }

    /** دکمه کیبورد پایین صفحه از روی متنش شناخته می‌شود. */
    public function match(Ctx $ctx, string $text): ?BotButton
    {
        return $this->all($ctx->bot->id)->first(fn (BotButton $b): bool => $b->keyboard === 'reply' && $b->caption() === $text && $this->allowed($ctx, $b));
    }

    /** @return Collection<int, BotButton> */
    public function visible(Ctx $ctx, ?int $parentId, string $keyboard): Collection
    {
        return $this->all($ctx->bot->id)->filter(fn (BotButton $b): bool => $b->parent_id === $parentId && $b->keyboard === $keyboard && $this->allowed($ctx, $b))->values();
    }

    /**
     * اگر ربات دکمه اختصاصی داشته باشد همان‌ها استفاده می‌شود، وگرنه منوی مشترک.
     *
     * @return Collection<int, BotButton>
     */
    public function all(int $botId): Collection
    {
        $rows = Cache::remember("menu:{$botId}:".Cache::get('menu-version', 0), 300, fn (): array => BotButton::query()->where('is_active', true)->forBot($botId)->orderBy('row')->orderBy('sort')->orderBy('id')->get()->map(fn (BotButton $b): array => $b->getAttributes())->all());
        $all = BotButton::hydrate($rows);
        $own = $all->where('bot_id', $botId);

        return ($own->isNotEmpty() ? $own : $all->whereNull('bot_id'))->values();
    }

    public static function flush(): void
    {
        Cache::forever('menu-version', (int) Cache::get('menu-version', 0) + 1);
    }

    private function allowed(Ctx $ctx, BotButton $button): bool
    {
        if (! $button->isLive()) {
            return false;
        }
        $rules = $button->conditions ?? [];
        if (! empty($rules['roles']) && array_intersect((array) $rules['roles'], $this->roles($ctx)) === []) {
            return false;
        }
        if (! empty($rules['service'])) {
            $has = $ctx->user->exists && $ctx->user->services()->whereIn('status', [ServiceStatus::Active, ServiceStatus::OnHold])->exists();
            if (($rules['service'] === 'has') !== $has) {
                return false;
            }
        }
        if (! empty($rules['from']) && ! empty($rules['to'])) {
            $now = now(config('platform.display_timezone'))->format('H:i');
            $inside = $rules['from'] <= $rules['to'] ? $now >= $rules['from'] && $now < $rules['to'] : $now >= $rules['from'] || $now < $rules['to'];
            if (! $inside) {
                return false;
            }
        }
        if ($button->action === 'webapp' && (! str_starts_with(self::webAppUrl($button, $ctx->bot->id), 'https://') || (empty($button->payload['url']) && ! setting('mini.enabled', true)))) {
            return false; // تلگرام کل پیام را با لینک غیر HTTPS رد می‌کند
        }
        if ($button->action === 'system') {
            // بخشی که در تنظیمات خاموش شده یا ماژولش غیرفعال است، در منو هم دیده نمی‌شود
            return isset($this->router->actions()[(string) ($button->payload['section'] ?? $button->key)]) && $this->sectionEnabled((string) ($button->payload['section'] ?? $button->key));
        }

        return true;
    }

    /** آدرس دلخواه مدیر یا مینی‌اپ خود فروشگاه برای همین ربات. */
    public static function webAppUrl(BotButton $button, int $botId): string
    {
        return (string) ($button->payload['url'] ?? '') ?: self::miniAppUrl($botId);
    }

    public static function miniAppUrl(int $botId): string
    {
        return rtrim((string) config('app.url'), '/').'/miniapp/'.$botId;
    }

    private function sectionEnabled(string $section): bool
    {
        return match ($section) {
            'referral' => (bool) setting('referral.enabled', true),
            'reseller' => (bool) setting('reseller.requests', true),
            'terms' => trim((string) setting('bot.terms', '')) !== '',
            'wheel', 'rewards' => Campaign::query()->active()->whereIn('type', ['wheel', 'join_reward', 'lottery'])->exists(),
            default => true,
        };
    }

    /** @return list<string> */
    private function roles(Ctx $ctx): array
    {
        $roles = [$ctx->user->exists && $this->pricing->resellerOf($ctx->user) !== null ? 'reseller' : 'user'];
        if ($ctx->admin() !== null) {
            $roles[] = 'admin';
        }

        return $roles;
    }

    /** @param Collection<int, BotButton> $buttons */
    private function fill(Screen $screen, Collection $buttons, int $botId): void
    {
        foreach ($buttons->groupBy('row') as $row) {
            $screen->row(...$row->map(fn (BotButton $b): array => $this->button($b, $botId))->values()->all());
        }
    }

    /** @return array<string,mixed> */
    private function button(BotButton $b, int $botId): array
    {
        $url = $b->action === 'webapp' ? self::webAppUrl($b, $botId) : (string) ($b->payload['url'] ?? '');

        return match (true) {
            $b->action === 'url' && $url !== '' => Btn::url($b->caption(), $url, $b->style),
            $b->action === 'webapp' => Btn::webApp($b->caption(), $url),
            default => Btn::cb($b->caption(), 'b:'.$b->id, $b->style),
        };
    }

    /**
     * @param  Collection<int, BotButton>  $buttons
     * @return array<string,mixed>
     */
    private function replyKeyboard(Collection $buttons): array
    {
        $rows = $buttons->groupBy('row')->map(fn (Collection $row): array => $row->map(fn (BotButton $b): array => array_filter(['text' => $b->caption(), 'style' => $b->style]))->values()->all())->values()->all();

        return ['keyboard' => $rows, 'resize_keyboard' => true, 'is_persistent' => true];
    }

    /**
     * پیش‌نمایش زنده منو در پنل مدیریت.
     *
     * @return list<list<array<string,mixed>>>
     */
    public function preview(int $botId, ?int $parentId, string $keyboard): array
    {
        $rows = [];
        foreach ($this->all($botId)->filter(fn (BotButton $b): bool => $b->parent_id === $parentId && $b->keyboard === $keyboard) as $button) {
            $rows[$button->row][] = ['id' => $button->id, 'text' => $button->caption(), 'style' => $button->style];
        }

        return array_values($rows);
    }

    public function userRole(User $user): string
    {
        return $this->pricing->resellerOf($user) !== null ? 'reseller' : 'user';
    }
}
