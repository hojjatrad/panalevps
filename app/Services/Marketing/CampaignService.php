<?php

declare(strict_types=1);

namespace App\Services\Marketing;

use App\Core\Support\Fa;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\TxType;
use App\Exceptions\ShopException;
use App\Models\Campaign;
use App\Models\CampaignEntry;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\User;
use App\Services\WalletService;
use App\Telegram\Api\TelegramClient;
use App\Telegram\Api\TelegramException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** کمپین‌ها: گردونه، جایزه عضویت، قرعه‌کشی، بازگشت خرید و هدیه ورود. هر جایزه فقط یک بار و در سقف بودجه پرداخت می‌شود. */
final class CampaignService
{
    public function __construct(private readonly WalletService $wallet, private readonly GiftCardService $codes) {}

    /** @return Collection<int, Campaign> */
    public function live(int $botId, string ...$types): Collection
    {
        return Campaign::query()->active()->forBot($botId)->whereIn('type', $types)->orderBy('id')->get();
    }

    /** چند بار دیگر می‌تواند گردونه را بچرخاند؛ کلید بعدی برای جلوگیری از چرخش تکراری. */
    public function wheelKey(User $user, Campaign $wheel): ?string
    {
        $today = now((string) config('platform.display_timezone'))->format('Y-m-d');
        $keys = match ((string) $wheel->option('limit', 'daily')) {
            'once' => ['once'],
            // هر خرید موفق در مدت کمپین یک چرخش می‌دهد
            'purchase' => Order::query()->where('user_id', $user->id)->where('status', OrderStatus::Completed)->where('total', '>', 0)->where('completed_at', '>=', $wheel->active_from ?? $wheel->created_at)->orderBy('id')->pluck('id')->map(fn (int $id): string => 'order-'.$id)->all(),
            default => [$today],
        };
        $used = CampaignEntry::query()->where('campaign_id', $wheel->id)->where('user_id', $user->id)->whereIn('entry_key', $keys)->pluck('entry_key')->all();

        return array_values(array_diff($keys, $used))[0] ?? null;
    }

    /**
     * جایزه‌هایی که واقعاً شانس برنده شدن دارند؛ جایزه با شانس صفر به کاربر نشان داده نمی‌شود.
     *
     * @return Collection<int, array<string,mixed>>
     */
    public function prizes(Campaign $wheel): Collection
    {
        return collect((array) $wheel->option('prizes', []))->filter(fn ($p): bool => is_array($p) && (int) ($p['weight'] ?? 0) > 0)->values()->map(function (array $p, int $i): array {
            /** @var array<string,mixed> $prize */
            $prize = [...$p, 'label' => (string) (($p['label'] ?? '') ?: 'پوچ'), 'index' => $i];

            return $prize;
        });
    }

    public function spin(User $user, Campaign $wheel): CampaignEntry
    {
        $key = $this->wheelKey($user, $wheel) ?? throw new ShopException((string) $wheel->option('limit') === 'purchase' ? 'با هر خرید یک چرخش تازه می‌گیرید.' : 'سهم چرخش شما تمام شده است. بعداً دوباره بیایید.');
        $prizes = $this->prizes($wheel);
        if ($prizes->isEmpty()) {
            throw new ShopException('گردونه هنوز جایزه ندارد.');
        }

        return $this->claim($wheel, $user, $key, function (Campaign $locked) use ($prizes): array {
            // جایزه‌هایی که از بودجه باقی‌مانده بیشترند از قرعه کنار می‌روند
            $affordable = $prizes->filter(fn (array $p): bool => ($p['type'] ?? '') !== 'balance' || $locked->hasBudgetFor((int) ($p['value'] ?? 0)))->values();
            if ($affordable->isEmpty()) {
                throw new ShopException('جایزه‌های این گردونه تمام شده است.');
            }
            $ticket = random_int(1, (int) $affordable->sum('weight'));
            foreach ($affordable as $prize) {
                $ticket -= (int) $prize['weight'];
                if ($ticket <= 0) {
                    return $prize;
                }
            }

            return (array) $affordable->last();
        });
    }

    /** جایزه عضویت: عضو بودن از خود تلگرام پرسیده می‌شود. */
    public function claimJoin(User $user, Campaign $campaign): CampaignEntry
    {
        try {
            $member = (array) TelegramClient::for($user->bot)->call('getChatMember', ['chat_id' => (string) $campaign->option('chat_id'), 'user_id' => $user->telegram_id]);
        } catch (TelegramException) {
            throw new ShopException('عضویت شما الان قابل بررسی نیست. کمی بعد دوباره امتحان کنید.');
        }
        if (! in_array($member['status'] ?? '', ['member', 'administrator', 'creator'], true)) {
            throw new ShopException('هنوز عضو کانال نشده‌اید.');
        }

        return $this->claim($campaign, $user, 'join', fn (): array => ['type' => (string) $campaign->option('prize_type', 'balance'), 'value' => (int) $campaign->option('amount'), 'label' => $campaign->name]);
    }

    public function welcome(User $user): void
    {
        foreach ($this->live($user->bot_id, 'welcome') as $campaign) {
            $this->quietly(fn () => $this->claim($campaign, $user, 'welcome', fn (): array => ['type' => (string) $campaign->option('prize_type', 'balance'), 'value' => (int) $campaign->option('amount'), 'label' => $campaign->name]));
        }
    }

    /** بعد از تحویل سفارش: بازگشت بخشی از خرید و شرکت در قرعه‌کشی. */
    public function afterOrder(Order $order): void
    {
        if ($order->total < 1 || $order->type === OrderType::GiftCard) {
            return;
        }
        foreach ($this->live($order->bot_id, 'cashback', 'lottery') as $campaign) {
            if ($order->total < (int) $campaign->option('min_order')) {
                continue;
            }
            if ($campaign->type === 'lottery') {
                $this->quietly(fn () => CampaignEntry::query()->create(['campaign_id' => $campaign->id, 'user_id' => $order->user_id, 'entry_key' => 'order-'.$order->id, 'created_at' => now()]));

                continue;
            }
            $amount = intdiv($order->total * min(100, (int) $campaign->option('percent')), 100);
            $cap = (int) $campaign->option('max');
            $amount = $cap > 0 ? min($cap, $amount) : $amount;
            $amount > 0 && $this->quietly(fn () => $this->claim($campaign, $order->user, 'order-'.$order->id, fn (): array => ['type' => 'balance', 'value' => $amount, 'label' => $campaign->name]));
        }
    }

    /**
     * قرعه‌کشی: هر خرید یک شانس است ولی هر نفر حداکثر یک بار برنده می‌شود.
     *
     * @return Collection<int, CampaignEntry>
     */
    public function draw(Campaign $lottery): Collection
    {
        if ($lottery->entries()->where('is_winner', true)->exists()) {
            throw new ShopException('این قرعه‌کشی قبلاً انجام شده است.');
        }
        $winners = collect();
        $pool = $lottery->entries()->with('user')->get()->shuffle()->unique('user_id')->filter(fn (CampaignEntry $e): bool => $e->user->is_active && ! $e->user->trashed());
        foreach ($pool->take(max(1, (int) $lottery->option('winners', 1))) as $entry) {
            DB::transaction(function () use ($entry, $lottery): void {
                $prize = ['type' => (string) $lottery->option('prize_type', 'balance'), 'value' => (int) $lottery->option('amount'), 'label' => $lottery->name];
                $entry->update(['is_winner' => true, 'result' => $this->give($lottery, $entry->user, $prize, 'lottery'), 'amount' => $prize['type'] === 'balance' ? $prize['value'] : 0]);
            });
            $winners->push($entry);
        }
        $lottery->update(['is_active' => false]);

        return $winners;
    }

    /**
     * ثبت یکتای شرکت و پرداخت جایزه در یک تراکنش.
     *
     * @param  callable(Campaign):array<string,mixed>  $choose
     */
    private function claim(Campaign $campaign, User $user, string $key, callable $choose): CampaignEntry
    {
        try {
            return DB::transaction(function () use ($campaign, $user, $key, $choose): CampaignEntry {
                $locked = Campaign::query()->whereKey($campaign->id)->lockForUpdate()->firstOrFail();
                $entry = CampaignEntry::query()->create(['campaign_id' => $campaign->id, 'user_id' => $user->id, 'entry_key' => $key, 'created_at' => now()]);
                $prize = $choose($locked);
                $amount = ($prize['type'] ?? '') === 'balance' ? (int) ($prize['value'] ?? 0) : 0;
                if (! $locked->hasBudgetFor($amount)) {
                    throw new ShopException('بودجه جایزه‌های این کمپین تمام شده است.');
                }
                $entry->update(['result' => $this->give($locked, $user, $prize, $key), 'amount' => $amount, 'prize_index' => $prize['index'] ?? null, 'is_winner' => ($prize['type'] ?? 'nothing') !== 'nothing']);

                return $entry;
            });
        } catch (UniqueConstraintViolationException) {
            throw new ShopException('شما قبلاً از این جایزه استفاده کرده‌اید.');
        }
    }

    /** @param array<string,mixed> $prize */
    private function give(Campaign $campaign, User $user, array $prize, string $key): string
    {
        $value = max(0, (int) ($prize['value'] ?? 0));
        switch ($prize['type'] ?? 'nothing') {
            case 'balance':
                $value > 0 && $this->wallet->apply($user, TxType::Gift, $value, $campaign->name, "campaign:{$campaign->id}:{$user->id}:{$key}", $campaign);
                Campaign::query()->whereKey($campaign->id)->increment('spent', $value);

                return Fa::money($value).' شارژ کیف پول';
            case 'points':
                User::query()->whereKey($user->id)->increment('points', $value);

                return Fa::digits($value).' امتیاز';
            case 'coupon':
                $code = Str::upper('W'.$this->codes->code(8));
                Coupon::query()->create(['bot_id' => $user->bot_id, 'user_id' => $user->id, 'code' => $code, 'type' => 'percent', 'value' => max(1, min(100, $value)), 'usage_limit' => 1, 'per_user_limit' => 1, 'active_until' => now()->addDays(max(1, (int) ($prize['days'] ?? 7)))]);

                return 'کد تخفیف '.Fa::digits($value).'٪: '.$code;
            default:
                return (string) (($prize['label'] ?? '') ?: 'پوچ');
        }
    }

    /** جایزه نباید ثبت‌نام یا تحویل سفارش را متوقف کند. */
    private function quietly(callable $callback): void
    {
        try {
            $callback();
        } catch (ShopException|UniqueConstraintViolationException) {
            // تکراری بودن یا تمام شدن بودجه خطا نیست
        }
    }
}
