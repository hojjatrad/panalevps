<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Enums\ServiceStatus;
use App\Exceptions\ShopException;
use App\Models\AppAccount;
use App\Models\Inbound;
use App\Models\Reservation;
use App\Models\Service;
use App\Models\User;
use App\Repositories\ServiceRepository;
use App\Repositories\UserRepository;
use App\Services\Media\QrRenderer;
use App\Services\Notify\ServiceDelivery;
use App\Services\Orders\Checkout;
use App\Services\Orders\OrderService;
use App\Services\Orders\PricingService;
use App\Services\Orders\ReservationService;
use App\Services\Orders\Storefront;
use App\Services\Vpn\CredentialService;
use App\Services\Vpn\SelfCare;
use App\Services\Vpn\ServiceManager;
use App\Telegram\Api\InputFile;
use App\Telegram\Ctx;
use App\Telegram\Support\Btn;
use App\Telegram\Support\Screen;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/** سرویس‌های کاربر: مشاهده، لینک و QR، تمدید، حجم و زمان اضافه، تعویض لینک، لوکیشن، انتقال و حساب نرم‌افزار. */
final class ServiceHandler
{
    private const PER_PAGE = 8;

    public function __construct(private readonly ServiceManager $manager, private readonly OrderService $orders, private readonly PricingService $pricing, private readonly CredentialService $credentials, private readonly QrRenderer $qr, private readonly ServiceRepository $rows, private readonly UserRepository $users, private readonly Storefront $shop, private readonly SelfCare $care, private readonly Checkout $checkout) {}

    public function index(Ctx $ctx): void
    {
        $page = max(1, $ctx->arg(0, 1));
        [$services, $total] = $this->rows->page($ctx->user, $page, self::PER_PAGE);
        if ($total === 0) {
            $ctx->show(Screen::make(bt('service.none'))->row(Btn::cb(bt('shop.open'), 'shop', 'success'))->back());

            return;
        }
        $screen = Screen::make(bt('service.list', ['count' => Fa::digits($total)]));
        foreach ($services as $s) {
            $left = $s->daysLeft() !== null && $s->status === ServiceStatus::Active ? ' • '.Fa::days($s->daysLeft()) : '';
            $screen->row(Btn::cb($s->status->emoji().' '.$s->name.$left, 'sv:'.$s->id));
        }
        if ($this->hasWaitingReservation($ctx->user)) {
            $screen->row(Btn::cb(bt('reservation.button'), 'sw'));
        }
        $ctx->show($screen->row($page > 1 ? Btn::cb(bt('common.newer'), 's:'.($page - 1)) : null, $total > $page * self::PER_PAGE ? Btn::cb(bt('common.older'), 's:'.($page + 1)) : null)
            ->row(Btn::cb(bt('service.claim'), 'scl'))->back());
    }

    /**
     * اگر جدول رزروها روی سرور اجرا نشده باشد، لیست سرویس‌ها نباید خراب شود؛ فقط دکمه رزرو نشان داده نمی‌شود
     * و خطا در گزارش ثبت می‌شود تا مایگریشن اجرا شود.
     */
    private function hasWaitingReservation(User $user): bool
    {
        try {
            return Reservation::query()->where('user_id', $user->id)->where('status', Reservation::WAITING)->exists();
        } catch (QueryException $e) {
            report($e);

            return false;
        }
    }

    public function view(Ctx $ctx, ?Service $service = null, ?string $notice = null): void
    {
        $s = $service ?? $this->own($ctx, $ctx->arg(0));
        if (! $this->care->fresh($s)) {
            $notice ??= bt('service.stale');
        }
        $can = $this->care->abilities($s);
        $screen = Screen::make(($notice !== null ? $notice."\n\n" : '').$this->describe($s));
        if ($s->status === ServiceStatus::Pending) {
            $ctx->show($screen->row(Btn::cb(bt('common.refresh'), 'sv:'.$s->id))->back('s'));

            return;
        }
        $screen->row(Btn::cb(bt('service.link'), 'sl:'.$s->id, 'primary'), $s->links ? Btn::cb(bt('service.configs'), 'sc:'.$s->id) : null);
        $screen->row($can['renew'] ? Btn::cb(bt('service.renew'), 'sr:'.$s->id, 'success') : null, $can['auto_renew'] ? Btn::cb(bt($s->auto_renew ? 'service.auto_on' : 'service.auto_off'), 'sa:'.$s->id) : null);
        $screen->row($can['volume'] ? Btn::cb(bt('service.add_volume'), 'sg:'.$s->id) : null, $can['days'] ? Btn::cb(bt('service.add_days'), 'sd:'.$s->id) : null);
        $account = $this->credentials->accountFor($s);
        $screen->row($account !== null ? Btn::cb(bt('service.account'), 'sac:'.$s->id) : null, Btn::cb(bt('service.tutorial'), 'h'));
        $screen->row($can['toggle'] ? Btn::cb(bt($s->is_active ? 'service.turn_off' : 'service.turn_on'), 'st:'.$s->id) : null, $can['revoke'] ? Btn::cb(bt('service.revoke'), 'sx:'.$s->id) : null);
        $screen->row($can['location'] ? Btn::cb(bt('service.location'), 'sm:'.$s->id) : null, $can['protocol'] ? Btn::cb(bt('service.protocol'), 'sp:'.$s->id) : null);
        $screen->row($can['transfer'] ? Btn::cb(bt('service.transfer'), 'sf:'.$s->id) : null);
        $screen->row(Btn::cb(bt('service.rename'), 'srn:'.$s->id), Btn::cb(bt('common.refresh'), 'sv:'.$s->id));
        if ($can['delete']) {
            $screen->row(Btn::cb(bt('service.delete'), 'sdl:'.$s->id, 'danger'));
        }
        $ctx->show($screen->back('s'));
    }

    public function describe(Service $s): string
    {
        $usage = $s->volume_bytes > 0 ? bt('service.usage', ['bar' => Fa::progress($s->usagePercent()), 'percent' => Fa::digits($s->usagePercent()), 'used' => Fa::bytes($s->used_bytes), 'total' => Fa::bytes($s->volume_bytes), 'left' => Fa::bytes((int) $s->remainingBytes())])
            : bt('service.usage_unlimited', ['used' => Fa::bytes($s->used_bytes)]);
        $time = match (true) {
            $s->status === ServiceStatus::OnHold => bt('service.time_hold', ['days' => Fa::days($s->days)]),
            $s->expires_at === null => bt('service.time_unlimited'),
            default => bt('service.time', ['bar' => Fa::progress($s->timePercent()), 'left' => $s->daysLeft() > 0 ? Fa::days((int) $s->daysLeft()) : bt('service.finished'), 'date' => Jalali::format($s->expires_at)]),
        };

        return bt('service.view', [
            'name' => $s->name, 'emoji' => $s->status->emoji(), 'status' => $s->status->label(), 'username' => $s->panel_username, 'location' => $s->server?->location?->label() ?? '—', 'usage' => new HtmlString($usage), 'time' => new HtmlString($time),
            'online' => $s->online_at !== null ? Fa::ago($s->online_at) : '—', 'devices' => $s->device_limit > 0 ? Fa::digits($s->device_limit) : (string) __('bot.units.unlimited'),
        ]);
    }

    /** لینک اشتراک با کیوآر برندشده. */
    public function link(Ctx $ctx): void
    {
        $s = $this->own($ctx, $ctx->arg(0));
        $link = $this->manager->publicLink($s);
        if ($link === null) {
            $ctx->args = [(string) $s->id];
            $this->configs($ctx);

            return;
        }
        $ctx->show(Screen::make(bt('service.link_text', ['name' => $s->name, 'link' => $link]))->photo($this->qr->branded($link, $s))
            ->row(Btn::copy(bt('service.copy_link'), $link))->row(Btn::cb(bt('service.tutorial'), 'h'), $s->links ? Btn::cb(bt('service.configs'), 'sc:'.$s->id) : null)->back('sv:'.$s->id));
    }

    public function configs(Ctx $ctx): void
    {
        $s = $this->own($ctx, $ctx->arg(0));
        $links = $s->links ?? [];
        if ($links === []) {
            throw new ShopException(bt('service.no_config'));
        }
        $text = '';
        $rest = [];
        foreach ($links as $i => $link) {
            $line = '<b>'.Fa::digits($i + 1).'.</b> <code>'.e($link)."</code>\n\n";
            mb_strlen($text.$line) < 3500 ? $text .= $line : $rest[] = $link;
        }
        $screen = Screen::make(bt('service.configs_text', ['name' => $s->name])."\n\n".trim($text));
        foreach (array_slice($links, 0, 6) as $i => $link) {
            $screen->row(Btn::copy(bt('service.copy_config', ['number' => Fa::digits($i + 1)]), $link));
        }
        // پیکربندی‌های بلند (WireGuard و OpenVPN) به شکل فایل هم فرستاده می‌شوند
        foreach ($links as $i => $link) {
            if (str_contains($link, "\n")) {
                $ctx->tg->call('sendDocument', ['chat_id' => $ctx->user->telegram_id, 'document' => InputFile::contents($link, ServiceDelivery::fileName($s, $link, $i))]);
            }
        }
        if ($rest !== []) {
            $ctx->tg->call('sendDocument', ['chat_id' => $ctx->user->telegram_id, 'document' => InputFile::contents(implode("\n", $links), Str::slug($s->panel_username).'.txt'), 'caption' => bt('service.configs_file')]);
        }
        $ctx->show($screen->back('sv:'.$s->id));
    }

    /** تمدید با همان پلن یا پلن‌های دیگر همان دسته. */
    public function renew(Ctx $ctx): void
    {
        $s = $this->own($ctx, $ctx->arg(0));
        $plans = $this->shop->renewalPlans($ctx->user, $s);
        if ($plans->isEmpty()) {
            throw new ShopException(bt('service.no_plan'));
        }
        $screen = Screen::make(bt('service.renew_text', ['name' => $s->name, 'mode' => bt(setting('services.renew_mode', 'reset') === 'add' ? 'service.renew_add' : 'service.renew_reset')]));
        $screen->row(Btn::cb(bt('reservation.button_renew'), "srb:{$s->id}"));
        foreach ($plans as $p) {
            $price = $p->type === 'custom' ? '' : ' | '.Fa::money($this->pricing->unitPrice($ctx->user, $p)[0]);
            $screen->row(Btn::cb(($p->id === $s->product_id ? '🔄 ' : '📦 ').$p->name.$price, "srp:{$s->id}:{$p->id}", $p->id === $s->product_id ? 'success' : null));
        }
        $ctx->show($screen->back('sv:'.$s->id));
    }

    public function renewWith(Ctx $ctx): void
    {
        $s = $this->own($ctx, $ctx->arg(0));
        $product = $this->shop->product($ctx->user, $ctx->arg(1)) ?? throw new ShopException(bt('shop.product_gone'));
        app(ShopHandler::class)->invoice($ctx, $this->orders->renew($ctx->user, $s, $product));
    }

    public function toggleAuto(Ctx $ctx): void
    {
        $s = $this->care->autoRenew($this->own($ctx, $ctx->arg(0)));
        $this->view($ctx, $s, bt($s->auto_renew ? 'service.auto_now_on' : 'service.auto_now_off'));
    }

    public function addVolume(Ctx $ctx): void
    {
        $this->addon($ctx, 'volume', 'sgx', [5, 10, 20, 30, 50, 100], (int) setting('services.gb_price', 0));
    }

    public function addDays(Ctx $ctx): void
    {
        $this->addon($ctx, 'days', 'sdx', [7, 10, 15, 30, 60, 90], (int) setting('services.day_price', 0));
    }

    /** @param list<int> $options */
    private function addon(Ctx $ctx, string $kind, string $verb, array $options, int $default): void
    {
        $s = $this->own($ctx, $ctx->arg(0));
        $price = (int) ($s->product?->option($kind === 'volume' ? 'gb_price' : 'day_price') ?: $default);
        $ctx->ask('addon', ['service' => $s->id, 'kind' => $kind]);
        $ctx->show(Screen::make(bt("service.ask_{$kind}", ['price' => Fa::money($price)]))->grid(array_map(fn (int $n): array => Btn::cb(($kind === 'volume' ? Fa::digits($n).' '.__('bot.units.gb') : Fa::days($n)).' | '.Fa::money($n * $price), "{$verb}:{$s->id}:{$n}"), $options))->back('sv:'.$s->id));
    }

    public function buyVolume(Ctx $ctx): void
    {
        $this->orderAddon($ctx, $ctx->arg(0), 'volume', $ctx->arg(1));
    }

    public function buyDays(Ctx $ctx): void
    {
        $this->orderAddon($ctx, $ctx->arg(0), 'days', $ctx->arg(1));
    }

    public function addonTyped(Ctx $ctx): void
    {
        $this->orderAddon($ctx, (int) $ctx->stateData('service'), (string) $ctx->stateData('kind'), Fa::parseAmount($ctx->text()) ?? 0);
    }

    private function orderAddon(Ctx $ctx, int $serviceId, string $kind, int $units): void
    {
        $order = $this->checkout->addon($ctx->user, $this->own($ctx, $serviceId), $kind, ['units' => $units]);
        $ctx->clearState();
        app(ShopHandler::class)->invoice($ctx, $order);
    }

    public function toggle(Ctx $ctx): void
    {
        $s = $this->care->toggle($this->own($ctx, $ctx->arg(0)));
        $this->view($ctx, $s, bt($s->is_active ? 'service.now_on' : 'service.now_off'));
    }

    public function askRevoke(Ctx $ctx): void
    {
        $s = $this->own($ctx, $ctx->arg(0));
        $ctx->show(Screen::make(bt('service.ask_revoke', ['name' => $s->name]))->row(Btn::cb(bt('service.revoke_yes'), 'sxx:'.$s->id, 'danger'), Btn::cb(bt('common.cancel'), 'sv:'.$s->id)));
    }

    public function revoke(Ctx $ctx): void
    {
        $this->care->revoke($this->own($ctx, $ctx->arg(0)));
        $this->link($ctx);
    }

    public function locations(Ctx $ctx): void
    {
        $s = $this->own($ctx, $ctx->arg(0));
        $servers = $this->care->destinations($s);
        $price = (int) setting('services.location_price', 0);
        $ctx->show(Screen::make(bt('service.locations', ['current' => $s->server?->location?->label() ?? '—', 'price' => $price > 0 ? Fa::money($price) : bt('shop.free')]))
            ->grid($servers->map(fn ($x): array => Btn::cb($x->location?->label() ?? '🌐 '.$x->name, "smm:{$s->id}:{$x->id}")))->back('sv:'.$s->id));
    }

    public function changeLocation(Ctx $ctx): void
    {
        $s = $this->own($ctx, $ctx->arg(0));
        $order = $this->checkout->move($ctx->user, $s, $ctx->arg(1));
        if ($order->total > 0) {
            app(ShopHandler::class)->invoice($ctx, $order);

            return;
        }
        $this->orders->pay($order->load('user.bot'));
        $ctx->show(Screen::make(bt('service.moving'))->back('sv:'.$s->id));
    }

    public function protocols(Ctx $ctx): void
    {
        $s = $this->own($ctx, $ctx->arg(0));
        $buttons = $this->care->protocols($s)->map(fn (Inbound $i): array => Btn::cb(Str::limit($i->name, 40).($i->protocol !== null && ! str_contains(strtolower($i->name), strtolower($i->protocol)) ? ' • '.strtoupper($i->protocol) : ''), "spp:{$s->id}:{$i->id}"));
        $ctx->show(Screen::make(bt('service.protocols', ['name' => $s->name]))->grid($buttons, 1)->back('sv:'.$s->id));
    }

    public function changeProtocol(Ctx $ctx): void
    {
        $s = $this->care->switchProtocol($this->own($ctx, $ctx->arg(0)), $ctx->arg(1));
        $this->view($ctx, $s, bt('service.protocol_changed'));
    }

    public function askTransfer(Ctx $ctx): void
    {
        $s = $this->own($ctx, $ctx->arg(0));
        if (! setting('services.user_transfer', false)) {
            throw new ShopException(bt('service.not_allowed'));
        }
        $ctx->ask('service_transfer', ['service' => $s->id]);
        $ctx->show(Screen::make(bt('service.ask_transfer', ['name' => $s->name]))->back('sv:'.$s->id));
    }

    public function transferTyped(Ctx $ctx): void
    {
        $s = $this->own($ctx, (int) $ctx->stateData('service'));
        $receiver = $this->users->receiver($ctx->user, $ctx->text());
        if ($receiver === null || ! setting('services.user_transfer', false)) {
            throw new ShopException(bt('wallet.no_receiver'));
        }
        $ctx->clearState();
        $ctx->show(Screen::make(bt('service.confirm_transfer', ['name' => $s->name, 'user' => $receiver->displayName()]))->row(Btn::cb(bt('common.confirm'), "sfc:{$s->id}:{$receiver->id}", 'success'), Btn::cb(bt('common.cancel'), 'sv:'.$s->id, 'danger')));
    }

    public function transfer(Ctx $ctx): void
    {
        $s = $this->own($ctx, $ctx->arg(0));
        $receiver = $this->users->active($ctx->bot->id, $ctx->arg(1)) ?? throw new ShopException(bt('service.not_allowed'));
        $this->care->transfer($ctx->user, $s, $receiver);
        $ctx->attempt('sendMessage', ['chat_id' => $receiver->telegram_id, 'parse_mode' => 'HTML', 'text' => bt('service.received', ['name' => $s->name, 'user' => $ctx->user->displayName()]), 'reply_markup' => ['inline_keyboard' => [[Btn::cb(bt('common.my_services'), 's')]]]]);
        $ctx->show(Screen::make(bt('service.transferred'))->back('s'));
    }

    /** نام کاربری و رمز نرم‌افزار اختصاصی. */
    public function account(Ctx $ctx, ?string $notice = null): void
    {
        $s = $this->own($ctx, $ctx->arg(0));
        $account = $this->credentials->accountFor($s) ?? $this->credentials->ensure($s) ?? throw new ShopException(bt('service.not_allowed'));
        $password = $this->credentials->reveal($account);
        $ctx->show(Screen::make(($notice !== null ? $notice."\n\n" : '').bt('service.account_text', [
            'username' => $account->username, 'password' => $password ?? bt('service.password_hidden'), 'status' => bt($account->is_active ? 'common.on' : 'common.off'), 'devices' => Fa::digits($account->devices()->whereNull('revoked_at')->count()), 'max' => Fa::digits($account->max_devices),
        ]))->row(Btn::copy(bt('service.copy_username'), $account->username), $password !== null ? Btn::copy(bt('service.copy_password'), $password) : null)
            ->row(Btn::cb(bt('service.new_password'), 'sap:'.$s->id), Btn::cb(bt('service.own_password'), 'sao:'.$s->id))
            ->row(Btn::cb(bt($account->is_active ? 'service.login_off' : 'service.login_on'), 'saa:'.$s->id), Btn::cb(bt('service.logout_all'), 'sal:'.$s->id))->back('sv:'.$s->id));
    }

    public function newPassword(Ctx $ctx): void
    {
        $account = $this->ownAccount($ctx);
        $password = $this->credentials->regenerate($account);
        $this->account($ctx, bt('service.password_new', ['password' => $password]));
    }

    public function askPassword(Ctx $ctx): void
    {
        $this->ownAccount($ctx);
        $ctx->ask('app_password', ['service' => $ctx->arg(0)]);
        $ctx->show(Screen::make(bt('service.ask_password'))->back('sac:'.$ctx->arg(0)));
    }

    public function passwordTyped(Ctx $ctx): void
    {
        $ctx->args = [(string) $ctx->stateData('service')];
        $password = Fa::en($ctx->text());
        SelfCare::assertPassword($password);
        $this->credentials->regenerate($this->ownAccount($ctx), $password);
        $ctx->attempt('deleteMessage', ['chat_id' => $ctx->user->telegram_id, 'message_id' => $ctx->message()['message_id'] ?? 0]); // رمز در تاریخچه چت نماند
        $ctx->clearState();
        $this->account($ctx, bt('service.password_changed'));
    }

    public function toggleAccount(Ctx $ctx): void
    {
        $account = $this->ownAccount($ctx);
        $this->credentials->setActive($account, ! $account->is_active);
        $this->account($ctx);
    }

    public function logoutAll(Ctx $ctx): void
    {
        $this->credentials->logoutAll($this->ownAccount($ctx));
        $this->account($ctx, bt('service.logged_out'));
    }

    public function askName(Ctx $ctx): void
    {
        $s = $this->own($ctx, $ctx->arg(0));
        $ctx->ask('service_name', ['service' => $s->id]);
        $ctx->show(Screen::make(bt('service.ask_name'))->back('sv:'.$s->id));
    }

    public function nameTyped(Ctx $ctx): void
    {
        $s = $this->own($ctx, (int) $ctx->stateData('service'));
        $this->care->rename($s, $ctx->text());
        $ctx->clearState();
        $this->view($ctx, $s, bt('common.saved'));
    }

    public function askDelete(Ctx $ctx): void
    {
        $s = $this->own($ctx, $ctx->arg(0));
        $ctx->show(Screen::make(bt('service.ask_delete', ['name' => $s->name]))->row(Btn::cb(bt('service.delete_yes'), 'sdd:'.$s->id, 'danger'), Btn::cb(bt('common.cancel'), 'sv:'.$s->id)));
    }

    public function delete(Ctx $ctx): void
    {
        $this->care->delete($this->own($ctx, $ctx->arg(0)));
        $ctx->args = [];
        $this->index($ctx);
    }

    /** وصل کردن سرویسی که قبلاً بیرون از ربات خریده شده، با فرستادن لینک آن. */
    public function askClaim(Ctx $ctx): void
    {
        $ctx->ask('claim');
        $ctx->show(Screen::make(bt('service.ask_claim'))->back('s'));
    }

    public function claimTyped(Ctx $ctx): void
    {
        if (! Cache::add("claim:{$ctx->user->id}", 1, 20)) {
            throw new ShopException(bt('common.too_fast'));
        }
        $found = $this->manager->findByLink($ctx->text(), $ctx->bot->id) ?? throw new ShopException(bt('service.claim_none'));
        $service = $this->manager->import($found[0], $found[1]->id, $ctx->user);
        $ctx->clearState();
        $this->view($ctx, $service->load('server.location', 'product'), bt('service.claimed'));
    }

    /** پلن‌های رزرو؛ همان پلن‌های تمدید. */
    public function reserveProducts(Ctx $ctx): void
    {
        $s = $this->own($ctx, $ctx->arg(0));
        $plans = $this->shop->renewalPlans($ctx->user, $s);
        if ($plans->isEmpty()) {
            throw new ShopException(bt('service.no_plan'));
        }
        $screen = Screen::make(bt('reservation.pick_plan'));
        foreach ($plans as $p) {
            $price = $p->type === 'custom' ? '' : ' | '.Fa::money($this->pricing->unitPrice($ctx->user, $p)[0]);
            $screen->row(Btn::cb('📦 '.$p->name.$price, "srbp:{$s->id}:{$p->id}"));
        }
        $ctx->show($screen->back("sv:{$s->id}"));
    }

    /** سرویس‌های خود مشتری که رزرو بعد از پایانشان انجام می‌شود. */
    public function reserveTargets(Ctx $ctx): void
    {
        $s = $this->own($ctx, $ctx->arg(0));
        $product = $this->shop->product($ctx->user, $ctx->arg(1)) ?? throw new ShopException(bt('shop.product_gone'));
        $screen = Screen::make(bt('reservation.pick_target', ['product' => $product->name]));
        $targets = Service::query()->where('user_id', $ctx->user->id)
            ->where('status', '!=', ServiceStatus::Deleted)->where('status', '!=', ServiceStatus::Pending)->orderBy('id')->get();
        foreach ($targets as $target) {
            $screen->row(Btn::cb('🔗 '.$target->name.($target->id === $s->id ? ' (همین سرویس)' : ''), "srbs:{$product->id}:{$target->id}"));
        }
        $ctx->show($screen->back("srbp:{$s->id}:{$product->id}"));
    }

    public function reserveWith(Ctx $ctx): void
    {
        $product = $this->shop->product($ctx->user, $ctx->arg(0)) ?? throw new ShopException(bt('shop.product_gone'));
        $after = $this->own($ctx, $ctx->arg(1));
        app(ShopHandler::class)->invoice($ctx, app(ReservationService::class)->book($ctx->user, $product, $after));
    }

    /** رزروهایی که هنوز فعال نشده‌اند؛ هرکدام را می‌شود لغو و پول را گرفت. */
    public function reservations(Ctx $ctx, ?string $notice = null): void
    {
        $rows = Reservation::query()->where('user_id', $ctx->user->id)->where('status', Reservation::WAITING)
            ->with(['product', 'afterService'])->orderBy('id')->get();
        $screen = Screen::make(($notice !== null ? $notice."\n\n" : '').bt($rows->isEmpty() ? 'reservation.none' : 'reservation.list'));
        foreach ($rows as $r) {
            $name = $r->product !== null ? $r->product->name : '';
            $screen->row(Btn::cb(bt('reservation.cancel_button', ['name' => $name]), 'swx:'.$r->id));
        }
        $ctx->show($screen->back('s'));
    }

    public function cancelReservation(Ctx $ctx): void
    {
        $r = Reservation::query()->where('user_id', $ctx->user->id)->whereKey($ctx->arg(0))->first() ?? throw new ShopException(bt('reservation.gone'));
        app(ReservationService::class)->cancel($r);
        $this->reservations($ctx, bt('reservation.cancelled'));
    }

    private function own(Ctx $ctx, int $id): Service
    {
        $service = $this->rows->own($ctx->user, $id) ?? throw new ShopException(bt('service.gone'));

        return $service->setRelation('bot', $ctx->bot);
    }

    private function ownAccount(Ctx $ctx): AppAccount
    {
        return $this->credentials->accountFor($this->own($ctx, $ctx->arg(0))) ?? throw new ShopException(bt('service.not_allowed'));
    }
}
