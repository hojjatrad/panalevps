<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Core\Hooks\Hooks;
use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\ServiceStatus;
use App\Enums\TxType;
use App\Jobs\FulfilOrder;
use App\Models\Bot;
use App\Models\GiftCard;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Reseller;
use App\Models\ResellerRequest;
use App\Models\ResellerTier;
use App\Models\Server;
use App\Models\Service;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Bots\BotManager;
use App\Services\Notify\Notifier;
use App\Services\Notify\ServiceDelivery;
use App\Telegram\Api\InputFile;
use App\Telegram\Support\Btn;
use App\Telegram\Support\Screen;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Throwable;

/** پیام‌های خودکار ربات به کاربر، نماینده و مدیران. هر متد به یک رویداد هسته وصل است. */
final class BotEvents
{
    public static function register(Hooks $hooks): void
    {
        foreach ([
            'order.completed' => 'orderCompleted', 'order.failed' => 'orderFailed', 'order.refunded' => 'orderRefunded', 'payment.paid' => 'paymentPaid', 'payment.receipt' => 'receiptSent', 'payment.rejected' => 'paymentRejected',
            'order.payment_left_in_wallet' => 'leftInWallet', 'service.status_changed' => 'serviceChanged', 'server.failed' => 'serverFailed', 'server.status' => 'serverStatus', 'service.orphan' => 'orphan',
            'reseller.low_balance' => 'resellerLow', 'reseller.requested' => 'resellerRequested', 'reseller.approved' => 'resellerApproved', 'reseller.rejected' => 'resellerRejected', 'reseller.upgraded' => 'resellerUpgraded', 'server.migrated' => 'serverMigrated', 'ticket.closed' => 'ticketClosed', 'wallet.changed' => 'walletChanged', 'user.registered' => 'userJoined',
            'ticket.opened' => 'ticketOpened', 'ticket.user_replied' => 'ticketReplied', 'ticket.answered' => 'ticketAnswered', 'settings.changed' => 'settingsChanged',
        ] as $hook => $method) {
            // شیء فقط هنگام رخ دادن رویداد ساخته می‌شود
            $hooks->on($hook, function (mixed ...$args) use ($method): void {
                app(self::class)->{$method}(...$args);
            }, 5);
        }
    }

    public function __construct(private readonly Notifier $notify, private readonly ServiceDelivery $delivery) {}

    /** @param list<string> $keys */
    public function settingsChanged(int $botId, array $keys): void
    {
        if (array_intersect($keys, ['mini.enabled', 'mini.menu', 'mini.button']) === []) {
            return;
        }
        $bots = Bot::query()->where('is_active', true)->whereNotNull('webhook_set_at')->when($botId > 0, fn ($q) => $q->whereKey($botId))->get();
        foreach ($bots as $bot) {
            app(BotManager::class)->publishMiniApp($bot);
        }
    }

    /** @param list<Service> $services */
    public function orderCompleted(Order $order, array $services): void
    {
        $user = $order->user->loadMissing('bot');
        if ($order->type === OrderType::New && $order->input('reserve_after') !== null) {
            $product = Product::query()->withTrashed()->find($order->product_id);
            $this->notify->user($user, fn (): Screen => Screen::make(bt('reservation.booked', ['name' => $product !== null ? $product->name : ''])));
        } elseif ($order->type === OrderType::New) {
            $this->delivery->deliver($user, $services);
        } elseif ($order->type === OrderType::GiftCard) {
            $card = GiftCard::query()->find((int) $order->input('gift_card_id'));
            $this->notify->user($user, fn (): ?Screen => $card === null ? null : Screen::make(bt('delivery.gift_card', ['code' => $card->code, 'amount' => Fa::money($card->amount), 'link' => $user->bot->link('gift_'.$card->code)]))->row(Btn::copy(bt('delivery.copy_gift'), $card->code))->row(Btn::cb(bt('common.home'), 'menu')));
        } elseif (isset($services[0])) {
            $service = $services[0];
            $this->notify->user($user, fn (): Screen => Screen::make(bt('delivery.'.$order->type->value, [
                'name' => $service->name, 'volume' => Fa::volume($service->volume_bytes), 'expire' => $service->expires_at !== null ? Jalali::format($service->expires_at) : (string) __('bot.units.unlimited'),
                'units' => Fa::digits((int) $order->input('units')), 'location' => $service->server?->location?->label() ?? '—',
            ]))->row(Btn::cb(bt('delivery.manage'), 'sv:'.$service->id, 'primary')));
        }
        if ($order->total > 0 || $order->type !== OrderType::New) {
            $this->notify->admins($user->bot, 'sales', fn (): Screen => Screen::make(bt('admin.note_sale', ['code' => $order->code, 'title' => $order->title(), 'amount' => Fa::money($order->total), 'user' => $user->displayName(), 'id' => (string) $user->telegram_id]))->row(Btn::cb(bt('admin.view_user'), 'a.uv:'.$user->id), Btn::cb(bt('admin.view_order'), 'a.ov:'.$order->id)));
        }
    }

    public function orderFailed(Order $order, bool $refunded): void
    {
        $user = $order->user->loadMissing('bot');
        if (! $refunded) {
            $this->notify->user($user, fn (): Screen => Screen::make(bt('order.failed', ['code' => $order->code]))->row(Btn::cb(bt('ticket.open'), 't')));
        }
        $this->notify->admins($user->bot->isReseller() ? null : $user->bot, 'servers', fn (): Screen => Screen::make(bt('admin.note_failed', ['code' => $order->code, 'title' => $order->title(), 'user' => $user->displayName(), 'error' => (string) $order->error, 'refunded' => bt($refunded ? 'admin.was_refunded' : 'admin.not_refunded')]))->row(Btn::cb(bt('admin.view_order'), 'a.ov:'.$order->id)));
    }

    public function orderRefunded(Order $order): void
    {
        $user = $order->user->loadMissing('bot');
        $this->notify->user($user, fn (): Screen => Screen::make(bt($order->completed_at === null ? 'order.failed_refunded' : 'order.refunded', ['code' => $order->code, 'amount' => Fa::money($order->total), 'balance' => Fa::money((int) $user->fresh()?->balance)]))->row(Btn::cb(bt('wallet.open'), 'w'), Btn::cb(bt('common.home'), 'menu')));
    }

    public function paymentPaid(Payment $payment): void
    {
        $payment->loadMissing('user.bot', 'method', 'order');
        $user = $payment->user;
        if (! $this->notify->isQuiet($user)) {
            $this->notify->user($user, fn (): Screen => Screen::make(bt('payment.success', ['amount' => Fa::money($payment->amount), 'reference' => $payment->reference ?: $payment->txid ?: '—']))->row(Btn::cb(bt('wallet.open'), 'w'), Btn::cb(bt('common.home'), 'menu')));
        }
        $this->notify->admins($user->bot, 'payments', fn (): Screen => Screen::make(bt('admin.note_payment', ['amount' => Fa::money($payment->amount), 'method' => $payment->method->title ?? $payment->gateway, 'user' => $user->displayName(), 'reference' => $payment->reference ?: $payment->txid ?: '—', 'for' => $payment->order?->title() ?? bt('admin.for_wallet')]))->row(Btn::cb(bt('admin.view_user'), 'a.uv:'.$user->id)));
    }

    public function receiptSent(Payment $payment, bool $duplicate): void
    {
        $payment->loadMissing('user.bot', 'order', 'bankCard');
        $this->notify->admins($payment->user->bot, 'receipts', fn (): Screen => self::receiptScreen($payment, $duplicate));
    }

    /** رسید با دکمه‌های تأیید و رد؛ در گروه و در پنل داخل ربات یکسان است. */
    public static function receiptScreen(Payment $payment, bool $duplicate = false): Screen
    {
        $user = $payment->user;
        $screen = Screen::make(bt('admin.receipt', [
            'id' => Fa::digits($payment->id), 'amount' => Fa::money($payment->payableToman()), 'rial' => Fa::number($payment->payable_rial), 'user' => $user->displayName(), 'telegram' => (string) $user->telegram_id, 'for' => $payment->order?->title() ?? bt('admin.for_wallet'),
            'card' => $payment->bankCard !== null ? Fa::card($payment->bankCard->number).' '.$payment->bankCard->holder : '—', 'date' => Jalali::format($payment->created_at), 'warning' => new HtmlString($duplicate ? "\n\n".bt('admin.duplicate_receipt') : ''),
        ]));
        $path = (string) $payment->receipt;
        if ($path !== '' && Storage::disk('local')->exists($path)) {
            if (str_ends_with($path, '.pdf')) {
                $screen->text .= "\n\n".bt('admin.receipt_pdf');
            } else {
                $screen->photo(InputFile::path(Storage::disk('local')->path($path)));
            }
        }

        return $screen->row(Btn::cb(bt('admin.approve'), 'a.pa:'.$payment->id, 'success'), Btn::cb(bt('admin.reject'), 'a.pr:'.$payment->id, 'danger'))->row(Btn::cb(bt('admin.view_user'), 'a.uv:'.$user->id));
    }

    public function paymentRejected(Payment $payment, string $reason): void
    {
        $payment->loadMissing('user.bot');
        $this->notify->user($payment->user, fn (): Screen => Screen::make(bt('payment.rejected', ['amount' => Fa::money($payment->payableToman()), 'reason' => $reason !== '' ? $reason : bt('payment.no_reason')]))->row(Btn::cb(bt('ticket.open'), 't'), Btn::cb(bt('common.home'), 'menu')));
    }

    /** پول رسیده ولی سفارش (مثلاً به‌خاطر تمام شدن موجودی) کامل نشده است. */
    public function leftInWallet(Order $order, Payment $payment, string $reason): void
    {
        $this->notify->user($order->user->loadMissing('bot'), fn (): Screen => Screen::make(bt('order.left_in_wallet', ['code' => $order->code, 'amount' => Fa::money($payment->amount), 'reason' => $reason]))->row(Btn::cb(bt('wallet.open'), 'w'), Btn::cb(bt('shop.open'), 'shop')));
    }

    /** پایان حجم یا زمان؛ برای هر دوره فقط یک بار. */
    public function serviceChanged(Service $service, ServiceStatus $before): void
    {
        $kind = match ($service->status) {
            ServiceStatus::Limited => 'limited', ServiceStatus::Expired => 'expired', ServiceStatus::Active => $before === ServiceStatus::OnHold ? 'started' : null, default => null,
        };
        if ($kind === null || in_array($kind, $service->notices ?? [], true)) {
            return;
        }
        $service->update(['notices' => [...($service->notices ?? []), $kind]]);
        $user = $service->user?->loadMissing('bot');
        if ($user === null || ! $user->wantsNotice(['limited' => 'volume', 'expired' => 'expiry', 'started' => 'connect'][$kind])) {
            return;
        }
        $this->notify->user($user, fn (): Screen => Screen::make(bt('notice.'.$kind, ['name' => $service->name, 'expire' => $service->expires_at !== null ? Jalali::format($service->expires_at) : '—']))
            ->row($kind !== 'started' && ! $service->is_test ? Btn::cb(bt('service.renew'), 'sr:'.$service->id, 'success') : null, $service->is_test ? Btn::cb(bt('shop.open'), 'shop', 'success') : Btn::cb(bt('delivery.manage'), 'sv:'.$service->id)));
    }

    public function serverFailed(Server $server, Throwable $error): void
    {
        $this->notify->adminsOnce('server-failed:'.$server->id, 1800, null, 'servers', fn (): Screen => Screen::make(bt('admin.note_server_failed', ['name' => $server->name, 'error' => $error->getMessage()]))->row(Btn::cb(bt('admin.view_server'), 'a.sv:'.$server->id)));
    }

    /** تغییر وضعیت سلامت سرور که پایش دوره‌ای تشخیص می‌دهد. */
    public function serverStatus(Server $server, string $before): void
    {
        if ($before === 'unknown' && $server->status === 'up') {
            return;
        }
        $this->notify->admins(null, 'servers', fn (): Screen => Screen::make(bt($server->status === 'up' ? 'admin.note_server_up' : 'admin.note_server_down', ['name' => $server->name, 'error' => (string) $server->last_error, 'services' => Fa::digits($server->services()->whereIn('status', [ServiceStatus::Active, ServiceStatus::OnHold])->count())]))->row(Btn::cb(bt('admin.view_server'), 'a.sv:'.$server->id)));
    }

    public function orphan(Service $service, Throwable $error): void
    {
        $this->notify->admins(null, 'servers', fn (): Screen => Screen::make(bt('admin.note_orphan', ['name' => $service->panel_username, 'server' => $service->server->name ?? '—', 'error' => $error->getMessage()])));
    }

    public function resellerLow(Reseller $reseller, Order $order, int $missing): void
    {
        $reseller->loadMissing('user.bot');
        $this->notify->user($reseller->user, fn (): Screen => Screen::make(bt('reseller.low_balance', ['code' => $order->code, 'missing' => Fa::money($missing)]))->row(Btn::cb(bt('wallet.top_up'), 'wt', 'success')));
        $this->notify->admins(null, 'resellers', fn (): Screen => Screen::make(bt('admin.note_reseller_low', ['name' => $reseller->title, 'code' => $order->code, 'missing' => Fa::money($missing)])));
    }

    public function resellerRequested(ResellerRequest $request): void
    {
        $request->loadMissing('user.bot');
        $this->notify->admins($request->user->bot, 'resellers', fn (): Screen => Screen::make(bt('admin.note_request', ['user' => $request->user->displayName(), 'id' => (string) $request->user->telegram_id, 'phone' => $request->user->phone ?? '—', 'text' => (string) ($request->answers['text'] ?? '')]))
            ->row(Btn::cb(bt('admin.approve'), 'a.qa:'.$request->id, 'success'), Btn::cb(bt('admin.reject'), 'a.qr:'.$request->id, 'danger'))->row(Btn::cb(bt('admin.view_user'), 'a.uv:'.$request->user_id)));
    }

    public function resellerApproved(Reseller $reseller): void
    {
        $reseller->loadMissing('user.bot', 'tier');
        $this->notify->user($reseller->user, fn (): Screen => Screen::make(bt('reseller.approved', ['tier' => $reseller->tier->name ?? '—', 'discount' => Fa::digits((float) ($reseller->tier->discount_percent ?? 0))]))->row(Btn::cb(bt('delivery.manage'), 'rs', 'success')));
    }

    public function resellerRejected(ResellerRequest $request, string $reason): void
    {
        $request->loadMissing('user.bot');
        $this->notify->user($request->user, fn (): Screen => Screen::make(bt('reseller.rejected', ['reason' => $reason]))->row(Btn::cb(bt('ticket.open'), 't')));
    }

    public function resellerUpgraded(Reseller $reseller, ResellerTier $tier): void
    {
        $this->notify->user($reseller->user->loadMissing('bot'), fn (): Screen => Screen::make(bt('reseller.upgraded', ['tier' => trim($tier->emoji.' '.$tier->name), 'discount' => Fa::digits($tier->discount_percent)])));
    }

    public function serverMigrated(Server $from, Server $to, int $done, int $failed): void
    {
        $this->notify->admins(null, 'servers', fn (): Screen => Screen::make(bt('admin.note_migrated', ['from' => $from->name, 'to' => $to->name, 'done' => Fa::digits($done), 'failed' => Fa::digits($failed)]))->row(Btn::cb(bt('admin.view_server'), 'a.sv:'.$to->id)));
    }

    /** بعد از بسته شدن توسط پشتیبانی، نظر کاربر پرسیده می‌شود. */
    public function ticketClosed(Ticket $ticket, string $by): void
    {
        if ($by === 'user' || $ticket->rating !== null) {
            return;
        }
        $ticket->loadMissing('user.bot');
        $stars = fn (int ...$n): array => array_map(fn (int $i): array => Btn::cb(str_repeat('⭐️', $i), "tt:{$ticket->id}:{$i}"), $n);
        $this->notify->user($ticket->user, fn (): Screen => Screen::make(bt('ticket.ask_rating', ['id' => Fa::digits($ticket->id)]))->row(...$stars(1, 2, 3))->row(...$stars(4, 5)));
    }

    /** نماینده کیف پولش را شارژ کرده؛ سفارش‌هایی که معطل موجودی او بودند ادامه پیدا می‌کنند. */
    public function walletChanged(WalletTransaction $tx): void
    {
        if ($tx->amount <= 0) {
            return;
        }
        $reseller = Reseller::query()->where('user_id', $tx->user_id)->first();
        if ($reseller !== null) {
            Order::query()->where('reseller_id', $reseller->id)->where('status', OrderStatus::Paid)->where('error', 'reseller_balance')->orderBy('id')->limit(200)->pluck('id')->each(fn (int $id) => FulfilOrder::dispatch($id)->afterCommit());
        }
        if ($tx->type === TxType::Commission) {
            $user = User::query()->with('bot')->find($tx->user_id);
            if ($user !== null) {
                $this->notify->user($user, fn (): Screen => Screen::make(bt('referral.earned', ['amount' => Fa::money($tx->amount), 'text' => (string) $tx->description, 'balance' => Fa::money($tx->balance_after)])));
            }
        }
    }

    public function userJoined(User $user): void
    {
        $referrer = $user->referrer?->loadMissing('bot');
        if ($referrer !== null && setting('referral.enabled', true, $user->bot_id)) {
            $this->notify->user($referrer, fn (): Screen => Screen::make(bt('referral.joined', ['name' => $user->displayName()])));
        }
    }

    /** @param array{type:string,id?:string,path?:string}|null $media */
    public function ticketOpened(Ticket $ticket, string $text, ?array $media): void
    {
        $this->ticketToAdmins($ticket, 'admin.note_ticket', $text, $media);
    }

    /** @param array{type:string,id?:string,path?:string}|null $media */
    public function ticketReplied(Ticket $ticket, string $text, ?array $media): void
    {
        $this->ticketToAdmins($ticket, 'admin.note_ticket_reply', $text, $media);
    }

    /** @param array{type:string,id?:string,path?:string}|null $media */
    private function ticketToAdmins(Ticket $ticket, string $key, string $text, ?array $media): void
    {
        $ticket->loadMissing('user.bot', 'department');
        $this->notify->admins($ticket->user->bot, 'tickets', function () use ($ticket, $key, $text, $media): Screen {
            $screen = Screen::make(bt($key, ['id' => (string) $ticket->id, 'subject' => $ticket->subject, 'department' => $ticket->department->name ?? '—', 'user' => $ticket->user->displayName(), 'text' => $text !== '' ? $text : '📎']));
            if ($media !== null) {
                $screen->media($media['type'], self::attachment($media['id'] ?? null, $media['path'] ?? null));
            }

            return $screen->row(Btn::cb(bt('admin.reply'), 'a.tr:'.$ticket->id, 'success'), Btn::cb(bt('admin.close_ticket'), 'a.tc:'.$ticket->id))->row(Btn::cb(bt('admin.view_user'), 'a.uv:'.$ticket->user_id));
        });
    }

    public function ticketAnswered(Ticket $ticket, TicketMessage $message): void
    {
        $ticket->loadMissing('user.bot');
        $this->notify->user($ticket->user, function () use ($ticket, $message): Screen {
            $screen = Screen::make(bt('ticket.answered', ['id' => Fa::digits($ticket->id), 'subject' => $ticket->subject, 'text' => (string) $message->body]))->row(Btn::cb(bt('ticket.reply'), 'tr:'.$ticket->id, 'success'), Btn::cb(bt('ticket.view'), 'tv:'.$ticket->id));
            $file = self::attachment($message->file_id, $message->file_path);

            return $file !== null ? $screen->media((string) $message->file_type, $file) : $screen;
        });
    }

    /** پیوست تلگرام با شناسه خودش فرستاده می‌شود و نیازی به آپلود دوباره ندارد؛ فایل آپلودشده از روی دیسک می‌رود. */
    private static function attachment(?string $id, ?string $path): string|InputFile|null
    {
        return $id ?? ($path !== null && Storage::disk('local')->exists($path) ? InputFile::path(Storage::disk('local')->path($path)) : null);
    }

    /** محصولی که مدیر به سرور وصل نکرده؛ در پنل هم هشدار داده می‌شود. */
    public static function productWarning(Product $product): ?string
    {
        return $product->servers()->active()->exists() ? null : 'این محصول به هیچ سرور فعالی وصل نیست و خرید آن ناموفق می‌شود.';
    }
}
