<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Enums\OrderStatus;
use App\Exceptions\ShopException;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Repositories\OrderRepository;
use App\Services\Orders\InvoicePdf;
use App\Services\Orders\OrderService;
use App\Services\Orders\PaymentService;
use App\Services\Orders\PricingService;
use App\Services\Orders\Storefront;
use App\Services\Vpn\ServerPicker;
use App\Telegram\Api\InputFile;
use App\Telegram\Ctx;
use App\Telegram\Support\Btn;
use App\Telegram\Support\Screen;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/** فروشگاه: برند ← دسته ← محصول ← لوکیشن ← فاکتور ← پرداخت. */
final class ShopHandler
{
    private const PER_PAGE = 8;

    private const MARKS = ['pending' => '🕓', 'paid' => '⏳', 'processing' => '⏳', 'completed' => '✅', 'failed' => '⚠️', 'cancelled' => '✖️', 'expired' => '⌛️', 'refunded' => '↩️'];

    public function __construct(private readonly PricingService $pricing, private readonly OrderService $orders, private readonly PaymentService $payments, private readonly ServerPicker $picker, private readonly Storefront $shop, private readonly OrderRepository $orderRows) {}

    public function open(Ctx $ctx): void
    {
        $brands = $this->shop->brands($ctx->user);
        if ($brands->count() === 1) {
            $this->listCategories($ctx, $this->shop->categories($ctx->user, $brands[0]->id), bt('shop.categories'), 'menu');

            return;
        }
        $loose = $this->shop->categories($ctx->user, null);
        if ($brands->isEmpty()) {
            $loose->isEmpty() ? $ctx->show(Screen::make(bt('shop.empty'))->back()) : $this->listCategories($ctx, $loose, bt('shop.categories'), 'menu');

            return;
        }
        $ctx->show(Screen::make(bt('shop.brands'))
            ->grid($brands->map(fn (Brand $b): array => Btn::cb('🏷 '.$b->name, 'br:'.$b->id)))
            ->grid($loose->map(fn (Category $c): array => Btn::cb($this->caption($c), 'cat:'.$c->id)))->back());
    }

    public function brand(Ctx $ctx): void
    {
        $brand = $this->shop->brand($ctx->user, $ctx->arg(0));
        if ($brand === null) {
            $this->open($ctx);

            return;
        }
        $this->listCategories($ctx, $this->shop->categories($ctx->user, $brand->id), bt('shop.brand', ['name' => $brand->name, 'description' => $brand->description ?? '']), 'shop');
    }

    public function category(Ctx $ctx): void
    {
        $category = $this->shop->category($ctx->user, $ctx->arg(0));
        if ($category === null) {
            $this->open($ctx);

            return;
        }
        $screen = Screen::make(bt('shop.category', ['name' => $category->name, 'description' => $category->description ?? '']))
            ->grid($this->shop->categories($ctx->user, null, $category->id)->map(fn (Category $c): array => Btn::cb($this->caption($c), 'cat:'.$c->id)));
        foreach ($this->shop->products($ctx->user, $category->id) as $product) {
            $screen->row(Btn::cb($this->productCaption($ctx, $product), 'p:'.$product->id));
        }
        $ctx->show($screen->back($this->backFrom($ctx, $category)));
    }

    /** صفحه‌ای که فقط یک گزینه دارد خودکار رد می‌شود؛ «بازگشت» هم باید از روی همان بپرد وگرنه کاربر به همین صفحه برمی‌گردد. */
    private function backFrom(Ctx $ctx, Category $category): string
    {
        if ($category->parent_id !== null) {
            return 'cat:'.$category->parent_id;
        }
        $brands = $this->shop->brands($ctx->user)->count();
        $siblings = $this->shop->categories($ctx->user, $category->brand_id)->count();
        if ($category->brand_id === null) {
            return $brands === 0 && $siblings <= 1 ? 'menu' : 'shop';
        }

        return $brands > 1 ? ($siblings > 1 ? 'br:'.$category->brand_id : 'shop') : ($siblings > 1 ? 'shop' : 'menu');
    }

    public function product(Ctx $ctx): void
    {
        $product = $this->shop->product($ctx->user, $ctx->arg(0));
        if ($product === null) {
            $ctx->toast(bt('shop.product_gone'), true);

            return;
        }
        [$price] = $product->type === 'custom' ? [0] : $this->pricing->unitPrice($ctx->user, $product);
        $lines = array_filter([
            $product->type === 'custom' ? null : bt('shop.line_volume', ['value' => Fa::volume($product->volume_bytes)]),
            $product->type === 'custom' ? null : bt('shop.line_days', ['value' => Fa::days($product->days)]),
            $product->device_limit > 0 ? bt('shop.line_devices', ['value' => Fa::digits($product->device_limit)]) : null,
            ($locations = $this->picker->locations($product, $ctx->bot))->isNotEmpty() ? bt('shop.line_locations', ['value' => $locations->map(fn ($l): string => $l->label())->implode('، ')]) : null,
            $product->stock !== null ? bt('shop.line_stock', ['value' => Fa::digits($product->stock)]) : null,
        ]);
        $priceLine = $product->type === 'custom' ? bt('shop.price_custom', ['gb' => Fa::money((int) ($product->custom['gb_price'] ?? 0)), 'day' => Fa::money((int) ($product->custom['day_price'] ?? 0))])
            : ($product->onSale() && $price < $product->price ? bt('shop.price_sale', ['old' => Fa::money($product->price), 'price' => Fa::money($price)]) : bt($price > 0 ? 'shop.price' : 'shop.price_free', ['price' => Fa::money($price)]));
        $screen = Screen::make(bt('shop.product', ['name' => $product->name, 'description' => $product->description ? "\n".$product->description : '', 'specs' => new HtmlString(implode("\n", $lines)), 'price' => new HtmlString($priceLine)]));
        $screen->row(Btn::cb(bt($product->type === 'test' ? 'shop.get_test' : 'shop.buy'), 'buy:'.$product->id, 'success'));
        if (! in_array($product->type, ['custom', 'test'], true) && ! empty($product->quantity_discounts)) {
            $screen->row(Btn::cb(bt('shop.buy_many'), 'qty:'.$product->id));
        }
        $ctx->show($screen->back('cat:'.$product->category_id));
    }

    /** گرفتن سرویس تست از منوی اصلی. */
    public function test(Ctx $ctx): void
    {
        $tests = $this->shop->tests($ctx->user);
        if ($tests->isEmpty()) {
            $ctx->show(Screen::make(bt('shop.no_test'))->back());

            return;
        }
        if ($tests->count() === 1) {
            $ctx->args = [(string) $tests[0]->id];
            $this->product($ctx);

            return;
        }
        $ctx->show(Screen::make(bt('shop.tests'))->grid($tests->map(fn (Product $p): array => Btn::cb('🎁 '.$p->name, 'p:'.$p->id)), 1)->back());
    }

    /** خرید: اگر چند لوکیشن باشد اول انتخاب می‌شود، بعد فاکتور ساخته می‌شود. داده دکمه: محصول، لوکیشن، تعداد */
    public function buy(Ctx $ctx): void
    {
        $product = $this->shop->product($ctx->user, $ctx->arg(0));
        if ($product === null) {
            throw new ShopException(bt('shop.product_gone'));
        }
        $location = $ctx->arg(1, -1);
        $quantity = max(1, min(50, $ctx->arg(2, 1)));
        $this->orders->assertCanBuy($ctx->user, $product, $quantity);
        $locations = $this->picker->locations($product, $ctx->bot);
        if ($location === -1 && $locations->count() > 1 && setting('shop.choose_location', true)) {
            $screen = Screen::make(bt('shop.locations', ['name' => $product->name]))->grid($locations->map(fn ($l): array => Btn::cb($l->label(), "buy:{$product->id}:{$l->id}:{$quantity}")));
            $ctx->show($screen->row(Btn::cb(bt('shop.any_location'), "buy:{$product->id}:0:{$quantity}"))->back('p:'.$product->id));

            return;
        }
        if ($product->type === 'custom') {
            $this->askVolume($ctx, $product, max(0, $location));

            return;
        }
        $order = $this->orders->buy($ctx->user, $product, array_filter(['quantity' => $quantity, 'location_id' => $location > 0 ? $location : null]));
        if ($order->total === 0) {
            $this->finishPaid($ctx, $this->orders->pay($order->load('user.bot')));

            return;
        }
        $this->invoice($ctx, $order);
    }

    public function quantity(Ctx $ctx): void
    {
        $product = $this->shop->product($ctx->user, $ctx->arg(0));
        if ($product === null) {
            throw new ShopException(bt('shop.product_gone'));
        }
        $screen = Screen::make(bt('shop.quantity', ['name' => $product->name]));
        $discounts = collect($product->quantity_discounts)->mapWithKeys(fn (array $d): array => [(int) ($d['min'] ?? 0) => (int) ($d['percent'] ?? 0)]);
        $options = collect([1, 2, 3, 5, 10])->merge($discounts->keys())->filter()->unique()->sort()->values();
        $screen->grid($options->map(function (int $q) use ($discounts, $product): array {
            $percent = $discounts->filter(fn (int $p, int $min): bool => $q >= $min)->max() ?? 0;

            return Btn::cb(bt('shop.quantity_option', ['count' => Fa::digits($q)]).($percent > 0 ? ' ('.Fa::digits($percent).'٪ 🔥)' : ''), "buy:{$product->id}:-1:{$q}");
        }));
        $ctx->show($screen->back('p:'.$product->id));
    }

    private function askVolume(Ctx $ctx, Product $product, int $location): void
    {
        $c = $product->custom ?? [];
        $min = max(1, (int) ($c['min_gb'] ?? 1));
        $max = max($min, (int) ($c['max_gb'] ?? 500));
        $ctx->ask('custom_gb', ['product' => $product->id, 'location' => $location]);
        $presets = collect([10, 20, 30, 50, 100, 200])->filter(fn (int $gb): bool => $gb >= $min && $gb <= $max);
        $ctx->show(Screen::make(bt('shop.ask_gb', ['min' => Fa::digits($min), 'max' => Fa::digits($max), 'price' => Fa::money((int) ($c['gb_price'] ?? 0))]))
            ->grid($presets->map(fn (int $gb): array => Btn::cb(Fa::digits($gb).' '.__('bot.units.gb'), "cgb:{$product->id}:{$location}:{$gb}")), 3)->back('p:'.$product->id));
    }

    public function customGbTyped(Ctx $ctx): void
    {
        $ctx->args = [(string) $ctx->stateData('product'), (string) $ctx->stateData('location'), (string) (Fa::parseAmount($ctx->text()) ?? 0)];
        $this->customGb($ctx);
    }

    public function customGb(Ctx $ctx): void
    {
        [$product, $location, $gb] = [$this->shop->product($ctx->user, $ctx->arg(0)), $ctx->arg(1), $ctx->arg(2)];
        $c = $product->custom ?? [];
        if ($product === null || $gb < max(1, (int) ($c['min_gb'] ?? 1)) || $gb > (int) ($c['max_gb'] ?? 500)) {
            throw new ShopException(bt('shop.bad_gb'));
        }
        [$min, $max] = [max(1, (int) ($c['min_days'] ?? 30)), max(1, (int) ($c['max_days'] ?? 365))];
        $ctx->ask('custom_days', ['product' => $product->id, 'location' => $location, 'gb' => $gb]);
        $presets = collect([30, 60, 90, 180, 365])->filter(fn (int $d): bool => $d >= $min && $d <= $max);
        $ctx->show(Screen::make(bt('shop.ask_days', ['gb' => Fa::digits($gb), 'min' => Fa::digits($min), 'max' => Fa::digits($max)]))
            ->grid($presets->map(fn (int $d): array => Btn::cb(Fa::days($d), "cdy:{$product->id}:{$location}:{$gb}:{$d}")), 3)->back('p:'.$product->id));
    }

    public function customDaysTyped(Ctx $ctx): void
    {
        $ctx->args = [(string) $ctx->stateData('product'), (string) $ctx->stateData('location'), (string) $ctx->stateData('gb'), (string) (Fa::parseAmount($ctx->text()) ?? 0)];
        $this->customDays($ctx);
    }

    public function customDays(Ctx $ctx): void
    {
        [$product, $location, $gb, $days] = [$this->shop->product($ctx->user, $ctx->arg(0)), $ctx->arg(1), $ctx->arg(2), $ctx->arg(3)];
        $c = $product->custom ?? [];
        if ($product === null || $gb < 1 || $days < max(1, (int) ($c['min_days'] ?? 30)) || $days > (int) ($c['max_days'] ?? 365)) {
            throw new ShopException(bt('shop.bad_days'));
        }
        $ctx->clearState();
        $this->invoice($ctx, $this->orders->buy($ctx->user, $product, array_filter(['gb' => $gb, 'days' => $days, 'location_id' => $location > 0 ? $location : null])));
    }

    /** فاکتور سفارش همراه روش‌های پرداخت. */
    public function invoice(Ctx $ctx, Order $order, ?string $notice = null): void
    {
        $order->loadMissing('user.bot', 'product', 'service');
        $order->setRelation('user', $ctx->user);
        $lines = collect($order->lines)->map(fn (array $l): string => bt('order.line', ['label' => $l['label'], 'amount' => Fa::money($l['amount'])]))->implode("\n");
        $due = $this->orders->due($order);
        $screen = Screen::make(($notice !== null ? $notice."\n\n" : '').bt('order.invoice', [
            'code' => $order->code, 'title' => $order->title(), 'lines' => new HtmlString($lines), 'total' => Fa::money($order->total), 'balance' => Fa::money($ctx->user->balance),
            'due' => new HtmlString($due > 0 && $ctx->user->balance > 0 ? "\n".bt('order.due', ['due' => Fa::money($due)]) : ''),
        ]));
        if ($due === 0) {
            $screen->row(Btn::cb(bt('order.pay_wallet', ['amount' => Fa::money($order->total)]), 'pay:'.$order->id, 'success'));
        }
        foreach ($due > 0 ? $this->payments->methodsFor($ctx->user, $due, $order->product_id) : [] as $method) {
            $screen->row(Btn::cb($method->caption(), "pm:{$method->id}:{$order->id}", 'success'));
        }
        if ($due > 0 && $this->payments->methodsFor($ctx->user, $due, $order->product_id)->isEmpty()) {
            $screen->text .= "\n\n".bt('order.no_method');
        }
        $coupon = $order->coupon_id === null ? Btn::cb(bt('order.coupon'), 'cpn:'.$order->id) : Btn::cb(bt('order.coupon_remove'), 'cpx:'.$order->id);
        $screen->row($order->type->acceptsCoupon() ? $coupon : null, Btn::cb(bt('order.cancel'), 'ocx:'.$order->id, 'danger'));
        $ctx->show($screen);
    }

    public function showOrder(Ctx $ctx): void
    {
        $this->invoice($ctx, $this->ownPending($ctx, $ctx->arg(0)));
    }

    public function pay(Ctx $ctx): void
    {
        $order = $this->ownPending($ctx, $ctx->arg(0));
        if ($this->orders->due($order) > 0) {
            $this->invoice($ctx, $order, bt('order.not_enough'));

            return;
        }
        $this->finishPaid($ctx, $this->orders->pay($order));
    }

    private function finishPaid(Ctx $ctx, Order $order): void
    {
        $order->refresh();
        // در حالت صف sync سرویس همین حالا ساخته شده و پیام تحویل فرستاده شده است
        if ($order->status !== OrderStatus::Completed) {
            $ctx->show(Screen::make(bt('order.processing', ['code' => $order->code]))->row(Btn::cb(bt('common.my_services'), 's')));

            return;
        }
        $ctx->show(Screen::make(bt('order.done', ['code' => $order->code]))->row($this->pdfButton($order))->row(Btn::cb(bt('common.my_services'), 's'), Btn::cb(bt('common.home'), 'menu')));
    }

    /** سفارش‌های کاربر؛ سفارش پرداخت‌نشده از همین‌جا ادامه پیدا می‌کند. */
    public function history(Ctx $ctx): void
    {
        $page = max(1, $ctx->arg(0, 1));
        $rows = $this->orderRows->page($ctx->user, $page, self::PER_PAGE);
        $screen = Screen::make(bt($rows->isEmpty() ? 'order.no_history' : 'order.history_title'));
        foreach ($rows->take(self::PER_PAGE) as $order) {
            $screen->row(Btn::cb(self::MARKS[$order->status->value].' '.$order->title().' | '.Fa::money($order->total), 'ov:'.$order->id));
        }
        $ctx->show($screen->row($page > 1 ? Btn::cb(bt('common.newer'), 'oh:'.($page - 1)) : null, $rows->count() > self::PER_PAGE ? Btn::cb(bt('common.older'), 'oh:'.($page + 1)) : null)->back('w'));
    }

    public function details(Ctx $ctx): void
    {
        $order = $this->orderRows->own($ctx->user, $ctx->arg(0)) ?? throw new ShopException(bt('order.unknown'));
        if ($order->status === OrderStatus::Pending) {
            $this->invoice($ctx, $order);

            return;
        }
        $lines = collect($order->lines)->map(fn (array $l): string => bt('order.line', ['label' => $l['label'], 'amount' => Fa::money($l['amount'])]))->implode("\n");
        $ctx->show(Screen::make(bt('order.details', ['code' => $order->code, 'title' => $order->title(), 'lines' => new HtmlString($lines), 'total' => Fa::money($order->total), 'status' => self::MARKS[$order->status->value].' '.$order->status->label(), 'date' => Jalali::format($order->paid_at ?? $order->created_at)]))
            ->row($order->service !== null && ! $order->service->trashed() && $order->service->user_id === $ctx->user->id ? Btn::cb(bt('order.open_service'), 'sv:'.$order->service_id) : null, $this->pdfButton($order))->back('oh'));
    }

    public function pdf(Ctx $ctx): void
    {
        $order = $this->orderRows->own($ctx->user, $ctx->arg(0)) ?? throw new ShopException(bt('order.unknown'));
        $invoice = app(InvoicePdf::class);
        $file = $invoice->render($order->setRelation('bot', $ctx->bot));
        $ctx->say(Screen::make(bt('order.pdf_caption', ['code' => $order->code]))->media('document', InputFile::contents($file, $invoice->name($order))));
    }

    /** @return array<string,mixed>|null */
    private function pdfButton(Order $order): ?array
    {
        return app(InvoicePdf::class)->available($order) ? Btn::cb(bt('order.pdf'), 'oi:'.$order->id) : null;
    }

    public function askCoupon(Ctx $ctx): void
    {
        $order = $this->ownPending($ctx, $ctx->arg(0));
        $ctx->ask('coupon', ['order' => $order->id]);
        $ctx->show(Screen::make(bt('order.ask_coupon'))->row(Btn::cb(bt('common.back'), 'o:'.$order->id)));
    }

    public function couponTyped(Ctx $ctx): void
    {
        $order = $this->ownPending($ctx, (int) $ctx->stateData('order'));
        $order = $this->orders->applyCoupon($order, Fa::normalize($ctx->text()));
        $ctx->clearState();
        $this->invoice($ctx, $order, bt('order.coupon_ok', ['amount' => Fa::money($order->discount)]));
    }

    public function removeCoupon(Ctx $ctx): void
    {
        $this->invoice($ctx, $this->orders->applyCoupon($this->ownPending($ctx, $ctx->arg(0)), null));
    }

    public function cancel(Ctx $ctx): void
    {
        $this->orders->cancel($this->ownPending($ctx, $ctx->arg(0)));
        $ctx->show(Screen::make(bt('order.cancelled'))->back());
    }

    private function ownPending(Ctx $ctx, int $id): Order
    {
        return $this->orderRows->pending($ctx->user, $id) ?? throw new ShopException(bt('order.closed'));
    }

    /** @param Collection<int, Category> $categories */
    private function listCategories(Ctx $ctx, Collection $categories, string $text, string $back): void
    {
        if ($categories->count() === 1) {
            $ctx->args = [(string) $categories[0]->id];
            $this->category($ctx);

            return;
        }
        $ctx->show(Screen::make($categories->isEmpty() ? bt('shop.empty') : $text)->grid($categories->map(fn (Category $c): array => Btn::cb($this->caption($c), 'cat:'.$c->id)))->back($back));
    }

    private function caption(Category $c): string
    {
        return trim(($c->emoji ?: '📁').' '.$c->name);
    }

    private function productCaption(Ctx $ctx, Product $product): string
    {
        if ($product->stock === 0) {
            return '🚫 '.$product->name;
        }
        if ($product->type === 'custom') {
            return '🎛 '.$product->name;
        }
        [$price] = $this->pricing->unitPrice($ctx->user, $product);

        return ($product->onSale() ? '🔥 ' : '').$product->name.' | '.($price > 0 ? Fa::money($price) : bt('shop.free'));
    }
}
