<?php

declare(strict_types=1);

namespace App\Telegram\Pipeline;

use App\Core\Settings\Settings;
use App\Exceptions\ShopException;
use App\Models\Bot;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Telegram\Api\TelegramClient;
use App\Telegram\Api\TelegramException;
use App\Telegram\BotRouter;
use App\Telegram\Ctx;
use App\Telegram\Handlers\TicketHandler;
use App\Telegram\Support\BotText;
use App\Telegram\Support\Screen;
use App\Vpn\PanelException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/** مسیر کامل یک آپدیت تلگرام: زمینه ربات، ثبت کاربر، دروازه‌های ورود، مسیریابی و مدیریت خطا. */
final class UpdateProcessor
{
    public function __construct(private readonly BotRouter $router, private readonly UserRegistrar $registrar, private readonly Gatekeeper $gate, private readonly MenuService $menu, private readonly Settings $settings, private readonly BotText $texts, private readonly ActivityLogger $activity) {}

    /** @param array<string,mixed> $update */
    public function handle(Bot $bot, array $update): void
    {
        $this->settings->useBot($bot->id);
        $this->texts->useBot($bot->id);
        $this->activity->clear();
        if ($bot->last_update_at === null || $bot->last_update_at->lt(now()->subMinute())) {
            Bot::query()->whereKey($bot->id)->toBase()->update(['last_update_at' => now()]);
        }
        if (isset($update['my_chat_member'])) {
            $this->registrar->membership($bot, $update['my_chat_member']);

            return;
        }
        $from = $update['callback_query']['from'] ?? $update['message']['from'] ?? $update['pre_checkout_query']['from'] ?? null;
        if (! is_array($from) || ! empty($from['is_bot'])) {
            return;
        }
        // آپدیت‌های یک کاربر پشت سر هم اجرا می‌شوند تا دو بار زدن سریع دکمه، دو کار موازی نسازد
        $lock = Cache::lock("tg-user:{$bot->id}:{$from['id']}", 30);
        try {
            $lock->block(12);
        } catch (LockTimeoutException) {
            return;
        }
        try {
            $this->process($bot, $update, $from);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string,mixed>  $update
     * @param  array<string,mixed>  $from
     */
    private function process(Bot $bot, array $update, array $from): void
    {
        $chat = $update['message']['chat'] ?? $update['callback_query']['message']['chat'] ?? ['type' => 'private'];
        $private = ($chat['type'] ?? '') === 'private';
        $text = trim((string) ($update['message']['text'] ?? ''));
        $payload = $private && preg_match('#^/start(?:@\w+)?\s+(\S{1,64})$#', $text, $m) === 1 ? $m[1] : '';
        $user = $this->registrar->resolve($bot, $from, $payload, $private);
        $ctx = new Ctx($bot, $user, TelegramClient::for($bot), $update);
        app()->setLocale($user->locale ?: $bot->locale);
        if ($this->flooding($ctx)) {
            return;
        }
        try {
            if (! $private) {
                $this->group($ctx);
            } elseif (($block = $this->gate->check($ctx)) === null) {
                $this->dispatch($ctx, $text, $payload);
            } elseif ($block instanceof Screen) {
                // لینک محصول یا هدیه بعد از کپچا و عضویت در کانال دنبال می‌شود
                $payload !== '' && Cache::put("start-link:{$user->id}", $payload, 3600);
                $ctx->show($block);
            } elseif ($this->gate->justPassed()) {
                $link = (string) Cache::pull("start-link:{$user->id}");
                if ($link === '' || ! $this->deepLink($ctx, $link)) {
                    $this->menu->home($ctx);
                }
            }
        } catch (ShopException $e) {
            $ctx->toast('⚠️ '.$e->getMessage(), true);
        } catch (PanelException $e) {
            report($e);
            $ctx->toast(bt('common.panel_error'), true);
        } catch (TelegramException $e) {
            if ($e->isUnreachable()) {
                User::query()->whereKey($user->id)->toBase()->update(['has_blocked_bot' => true]);
            } else {
                report($e);
                $this->apologize($ctx);
            }
        } catch (Throwable $e) {
            report($e);
            $this->apologize($ctx);
        }
        $ctx->finish();
    }

    /** کاربر نباید بی‌جواب بماند. اگر خود تلگرام مشکل داشته باشد، این پیام هم بی‌صدا رد می‌شود. */
    private function apologize(Ctx $ctx): void
    {
        try {
            $ctx->toast(bt('common.error'), true);
        } catch (TelegramException $e) {
            report($e);
        }
    }

    private function dispatch(Ctx $ctx, string $text, string $payload): void
    {
        if (isset($ctx->update['pre_checkout_query']) || isset($ctx->update['message']['successful_payment'])) {
            $this->call($this->router->findCallback('stars'), $ctx);

            return;
        }
        if ($ctx->isCallback()) {
            [$verb, $args] = $this->parse((string) ($ctx->update['callback_query']['data'] ?? ''));
            $ctx->args = $args;
            // دکمه یعنی کاربر از گفتگوی متنی قبلی خارج شده است
            $ctx->clearState();
            if ($this->isAdminVerb($verb) && ! $this->enterAdmin($ctx)) {
                return;
            }
            $this->call($this->router->findCallback($verb), $ctx, fn () => $ctx->toast(bt('common.expired_button'), true));

            return;
        }
        if (str_starts_with($text, '/')) {
            $ctx->clearState();
            $command = strtolower(explode('@', explode(' ', substr($text, 1))[0])[0]);
            if ($payload !== '' && $this->deepLink($ctx, $payload)) {
                return;
            }
            $this->call($this->router->findCommand($command), $ctx, fn () => $this->menu->home($ctx));

            return;
        }
        // دکمه‌های کیبورد پایین صفحه بر حالت گفتگو مقدم‌اند تا کاربر هیچ‌وقت در یک مرحله گیر نکند
        if ($text !== '' && ($button = $this->menu->match($ctx, $text)) !== null) {
            $ctx->clearState();
            $this->menu->open($ctx, $button);

            return;
        }
        $state = (string) ($ctx->user->state['name'] ?? '');
        if (str_starts_with($state, 'admin_') && ! $this->enterAdmin($ctx)) {
            $ctx->clearState();

            return;
        }
        if ($state !== '' && time() - (int) ($ctx->user->state['at'] ?? 0) < 86400) {
            $this->call($this->router->findState($state), $ctx, fn () => $this->menu->home($ctx));

            return;
        }
        $this->menu->home($ctx, bt('common.not_understood'));
    }

    /** لینک‌های ورود مثل ?start=p_12 مستقیم به محصول یا بخش موردنظر می‌روند. */
    private function deepLink(Ctx $ctx, string $payload): bool
    {
        [$verb, $value] = array_pad(explode('_', $payload, 2), 2, '');
        $target = ['p' => 'p', 'cat' => 'cat', 'br' => 'br', 'gift' => 'gift', 'shop' => 'shop', 'wallet' => 'w', 'services' => 's', 'support' => 't', 'test' => 'test', 'camp' => 'cp', 'web' => 'web'][$verb] ?? null;
        $route = $target !== null ? $this->router->findCallback($target) : null;
        if ($route === null) {
            return false;
        }
        $ctx->args = $value !== '' ? [$value] : [];
        $this->call($route, $ctx);

        return true;
    }

    /** در گروه ادمین فقط مدیرها می‌توانند دکمه بزنند یا به تیکت پاسخ دهند. */
    private function group(Ctx $ctx): void
    {
        if ($ctx->admin() === null) {
            $ctx->isCallback() && $ctx->toast(bt('admin.not_allowed'), true);

            return;
        }
        if (! $ctx->isCallback()) {
            app(TicketHandler::class)->groupReply($ctx);

            return;
        }
        [$verb, $args] = $this->parse((string) ($ctx->update['callback_query']['data'] ?? ''));
        $ctx->args = $args;
        if ($this->isAdminVerb($verb) && $this->enterAdmin($ctx)) {
            $this->call($this->router->findCallback($verb), $ctx);
        }
    }

    private function isAdminVerb(string $verb): bool
    {
        return $verb === 'a' || str_starts_with($verb, 'a.');
    }

    /** مدیر بودن در هر بار فشردن دکمه دوباره بررسی می‌شود و کارهایش در گزارش فعالیت به نام خودش ثبت می‌شود. */
    private function enterAdmin(Ctx $ctx): bool
    {
        $admin = $ctx->admin();
        if ($admin === null) {
            $ctx->toast(bt('admin.not_allowed'), true);

            return false;
        }
        $this->activity->actingAs('admin', $admin->id, $admin->name);

        return true;
    }

    /**
     * @param  array{0:class-string,1:string}|null  $route
     * @param  (callable():void)|null  $otherwise
     */
    private function call(?array $route, Ctx $ctx, ?callable $otherwise = null): void
    {
        if ($route === null) {
            $otherwise !== null && $otherwise();

            return;
        }
        app($route[0])->{$route[1]}($ctx);
    }

    /** @return array{0:string,1:list<string>} */
    private function parse(string $data): array
    {
        $parts = explode(':', $data);

        return [(string) array_shift($parts), $parts];
    }

    private function flooding(Ctx $ctx): bool
    {
        $key = "tg-rate:{$ctx->user->id}";
        $limit = max(10, (int) setting('bot.rate_limit', 40));
        if (! RateLimiter::tooManyAttempts($key, $limit)) {
            RateLimiter::hit($key, 60);

            return false;
        }
        if (Cache::add("tg-rate-warned:{$ctx->user->id}", 1, 60)) {
            $ctx->toast(bt('common.too_fast'), true);
        }

        return true;
    }
}
