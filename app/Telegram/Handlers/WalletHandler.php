<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Exceptions\ShopException;
use App\Models\Payment;
use App\Models\WalletTransaction;
use App\Repositories\PaymentRepository;
use App\Repositories\UserRepository;
use App\Services\Marketing\GiftCardService;
use App\Services\Marketing\LoyaltyService;
use App\Services\Orders\Checkout;
use App\Services\Orders\OrderService;
use App\Services\Orders\PaymentService;
use App\Services\WalletService;
use App\Telegram\Ctx;
use App\Telegram\Support\Btn;
use App\Telegram\Support\Screen;
use Illuminate\Support\HtmlString;

/** کیف پول: موجودی، شارژ، تاریخچه، انتقال و کارت هدیه. */
final class WalletHandler
{
    private const PER_PAGE = 8;

    public function __construct(private readonly WalletService $wallet, private readonly PaymentService $payments, private readonly GiftCardService $gifts, private readonly OrderService $orders, private readonly UserRepository $users, private readonly PaymentRepository $paymentRows) {}

    public function open(Ctx $ctx): void
    {
        $user = $ctx->user;
        $screen = Screen::make(bt('wallet.main', ['balance' => Fa::money($user->balance), 'credit' => new HtmlString($user->credit_limit > 0 ? "\n".bt('wallet.credit', ['amount' => Fa::money($user->credit_limit)]) : ''), 'points' => Fa::digits($user->points)]))
            ->row(Btn::cb(bt('wallet.top_up'), 'wt', 'success'))
            ->row(Btn::cb(bt('wallet.history'), 'wh'), Btn::cb(bt('order.history'), 'oh'))
            ->row(Btn::cb(bt('wallet.payments'), 'wp'))
            ->row(Btn::cb(bt('wallet.gift'), 'gift'), setting('wallet.gift_sale', true) ? Btn::cb(bt('wallet.buy_gift'), 'gb') : null);
        if (setting('loyalty.enabled', false) && $user->points > 0) {
            $screen->row(Btn::cb(bt('wallet.points', ['points' => Fa::digits($user->points)]), 'lp'));
        }
        if (setting('wallet.transfer', false)) {
            $screen->row(Btn::cb(bt('wallet.transfer'), 'wx'));
        }
        $ctx->show($screen->back());
    }

    public function topUp(Ctx $ctx): void
    {
        $min = (int) setting('wallet.min', 10000);
        $max = (int) setting('wallet.max', 50000000);
        $ctx->ask('wallet_amount');
        $presets = collect([50000, 100000, 200000, 300000, 500000, 1000000])->filter(fn (int $a): bool => $a >= $min && $a <= $max);
        $ctx->show(Screen::make(bt('wallet.ask_amount', ['min' => Fa::money($min), 'max' => Fa::money($max)]))->grid($presets->map(fn (int $a): array => Btn::cb(Fa::money($a), 'wa:'.$a)))->back('w'));
    }

    public function amountTyped(Ctx $ctx): void
    {
        $ctx->args = [(string) (Fa::parseAmount($ctx->text()) ?? 0)];
        $this->methods($ctx);
    }

    public function methods(Ctx $ctx): void
    {
        $amount = $ctx->arg(0);
        Checkout::assertAmount($amount);
        $ctx->clearState();
        $methods = $this->payments->methodsFor($ctx->user, $amount);
        $screen = Screen::make(bt($methods->isEmpty() ? 'order.no_method' : 'wallet.methods', ['amount' => Fa::money($amount)]));
        foreach ($methods as $method) {
            $screen->row(Btn::cb($method->caption(), "tm:{$method->id}:{$amount}", 'success'));
        }
        $ctx->show($screen->back('wt'));
    }

    public function history(Ctx $ctx): void
    {
        $page = max(1, $ctx->arg(0, 1));
        $rows = $this->users->transactions($ctx->user, $page, self::PER_PAGE);
        $text = $rows->take(self::PER_PAGE)->map(fn (WalletTransaction $t): string => bt('wallet.row', ['sign' => $t->amount >= 0 ? '🟢 +' : '🔴 −', 'amount' => Fa::money(abs($t->amount)), 'type' => $t->type->label(), 'text' => (string) $t->description, 'date' => Jalali::format($t->created_at)]))->implode("\n\n");
        $ctx->show(Screen::make(bt('wallet.history_title')."\n\n".($text !== '' ? $text : bt('wallet.no_history')))
            ->row($page > 1 ? Btn::cb(bt('common.newer'), 'wh:'.($page - 1)) : null, $rows->count() > self::PER_PAGE ? Btn::cb(bt('common.older'), 'wh:'.($page + 1)) : null)->back('w'));
    }

    public function askGift(Ctx $ctx): void
    {
        if (($ctx->args[0] ?? '') !== '') {
            $this->redeem($ctx, $ctx->args[0]);

            return;
        }
        $ctx->ask('gift');
        $ctx->show(Screen::make(bt('wallet.ask_gift'))->back('w'));
    }

    public function giftTyped(Ctx $ctx): void
    {
        $this->redeem($ctx, $ctx->text());
    }

    private function redeem(Ctx $ctx, string $code): void
    {
        $amount = $this->gifts->redeem($ctx->user, $code);
        $ctx->clearState();
        $ctx->show(Screen::make(bt('wallet.gift_ok', ['amount' => Fa::money($amount), 'balance' => Fa::money($ctx->user->balance)]))->back('w'));
    }

    /** خرید کارت هدیه برای دیگران؛ پس از پرداخت، کد و لینک آن فرستاده می‌شود. */
    public function buyGift(Ctx $ctx): void
    {
        if (! setting('wallet.gift_sale', true)) {
            throw new ShopException(bt('service.not_allowed'));
        }
        if ($ctx->arg(0) > 0) {
            app(ShopHandler::class)->invoice($ctx, $this->orders->giftCard($ctx->user, $ctx->arg(0)));

            return;
        }
        $ctx->ask('gift_amount');
        $ctx->show(Screen::make(bt('wallet.ask_gift_amount'))->grid(array_map(fn (int $a): array => Btn::cb(Fa::money($a), 'gb:'.$a), [50000, 100000, 200000, 500000]))->back('w'));
    }

    public function giftAmountTyped(Ctx $ctx): void
    {
        $order = $this->orders->giftCard($ctx->user, Fa::parseAmount($ctx->text()) ?? 0);
        $ctx->clearState();
        app(ShopHandler::class)->invoice($ctx, $order);
    }

    /** تبدیل امتیاز وفاداری به موجودی کیف پول. */
    public function points(Ctx $ctx): void
    {
        $loyalty = app(LoyaltyService::class);
        if (($ctx->args[0] ?? '') === 'yes') {
            $amount = $loyalty->convert($ctx->user);
            $ctx->show(Screen::make(bt('wallet.points_ok', ['amount' => Fa::money($amount), 'balance' => Fa::money($ctx->user->balance)]))->back('w'));

            return;
        }
        $ctx->show(Screen::make(bt('wallet.points_text', ['points' => Fa::digits($ctx->user->points), 'value' => Fa::money($loyalty->value($ctx->user->points)), 'min' => Fa::digits((int) setting('loyalty.min', 100))]))->row(Btn::cb(bt('wallet.points_convert'), 'lp:yes', 'success'))->back('w'));
    }

    public function askTransfer(Ctx $ctx): void
    {
        $this->assertTransfer();
        $ctx->ask('transfer_to');
        $ctx->show(Screen::make(bt('wallet.ask_receiver', ['id' => (string) $ctx->user->telegram_id]))->back('w'));
    }

    public function transferTo(Ctx $ctx): void
    {
        $this->assertTransfer();
        $receiver = $this->users->receiver($ctx->user, $ctx->text()) ?? throw new ShopException(bt('wallet.no_receiver'));
        $ctx->ask('transfer_amount', ['to' => $receiver->id]);
        $ctx->show(Screen::make(bt('wallet.ask_transfer_amount', ['name' => $receiver->displayName(), 'balance' => Fa::money($ctx->user->balance)]))->back('w'));
    }

    public function transferAmount(Ctx $ctx): void
    {
        $this->assertTransfer();
        $amount = Fa::parseAmount($ctx->text());
        $receiver = $this->users->active($ctx->bot->id, (int) $ctx->stateData('to'));
        if ($amount === null || $receiver === null) {
            throw new ShopException(bt('wallet.bad_transfer'));
        }
        $ctx->clearState();
        $ctx->show(Screen::make(bt('wallet.confirm_transfer', ['amount' => Fa::money($amount), 'name' => $receiver->displayName()]))->row(Btn::cb(bt('common.confirm'), "wxc:{$receiver->id}:{$amount}:".substr((string) time(), -6), 'success'), Btn::cb(bt('common.cancel'), 'w', 'danger')));
    }

    public function transferConfirmed(Ctx $ctx): void
    {
        $this->assertTransfer();
        $receiver = $this->users->active($ctx->bot->id, $ctx->arg(0)) ?? throw new ShopException(bt('wallet.no_receiver'));
        $receiver->setRelation('bot', $ctx->bot);
        // کلید از خود دکمه ساخته می‌شود تا دو بار زدن آن دو انتقال نسازد
        $this->wallet->transfer($ctx->user, $receiver, $ctx->arg(1), "tr:{$ctx->user->id}:{$receiver->id}:{$ctx->arg(1)}:".($ctx->args[2] ?? ''));
        $ctx->show(Screen::make(bt('wallet.transfer_ok', ['amount' => Fa::money($ctx->arg(1)), 'name' => $receiver->displayName(), 'balance' => Fa::money($ctx->user->balance)]))->back('w'));
    }

    private function assertTransfer(): void
    {
        if (! setting('wallet.transfer', false)) {
            throw new ShopException(bt('wallet.transfer_off'));
        }
    }

    /** پرداخت‌های ناتمام یا در انتظار تأیید کاربر. */
    public function payments(Ctx $ctx): void
    {
        $open = $this->paymentRows->open($ctx->user);
        $ctx->show(Screen::make($open->isEmpty() ? bt('wallet.no_payments') : bt('wallet.open_payments'))->grid($open->map(fn (Payment $p): array => Btn::cb(Fa::money($p->amount).' • '.$p->status->label(), 'pc:'.$p->id)), 1)->back('w'));
    }
}
