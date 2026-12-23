<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Client;

use App\Core\Support\Fa;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Exceptions\ApiException;
use App\Http\Presenters\ClientPresenter;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Repositories\CatalogRepository;
use App\Repositories\OrderRepository;
use App\Services\Orders\Checkout;
use App\Services\Orders\InvoicePdf;
use App\Services\Orders\OrderService;
use App\Services\Orders\Storefront;
use App\Services\Security\ClientSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * فروشگاه و سفارش. حساب یک سرویس فقط همان سرویس را تمدید می‌کند و باید کل مبلغ را از درگاه بپردازد،
 * چون کیف پول مال صاحب حساب است.
 */
final class OrderController
{
    public function __construct(private readonly ClientPresenter $present, private readonly Checkout $checkout, private readonly OrderRepository $orders, private readonly OrderService $service) {}

    public function shop(ClientSession $session, Storefront $shop, CatalogRepository $catalog): JsonResponse
    {
        $products = $shop->all($session->user);

        return response()->json([
            'brands' => $shop->brands($session->user)->map(fn (Brand $b): array => ['id' => $b->id, 'name' => $b->name, 'description' => $b->description, 'color' => $b->color]),
            'categories' => $catalog->allCategories($session->user->bot_id)->map(fn (Category $c): array => $this->present->category($c)),
            'products' => $products->map(fn (Product $p): array => $this->present->product($session->user, $p)),
        ]);
    }

    public function product(ClientSession $session, Storefront $shop, int $id): JsonResponse
    {
        $product = $shop->product($session->user, $id) ?? throw ApiException::notFound('این محصول');

        return response()->json(['product' => $this->present->product($session->user, $product, true)]);
    }

    /** قیمت پیش از ثبت سفارش؛ پلن دلخواه و تخفیف تعداد با همین محاسبه می‌شوند. */
    public function quote(Request $request, ClientSession $session, int $id): JsonResponse
    {
        $data = $request->validate(['quantity' => ['nullable', 'integer', 'min:1', 'max:50'], 'gb' => ['nullable', 'integer', 'min:1'], 'days' => ['nullable', 'integer', 'min:1'], 'coupon' => ['nullable', 'string', 'max:40']]);
        $quote = $this->checkout->quote($session->user, ['product_id' => $id] + $data);

        return response()->json(['subtotal' => $quote->subtotal, 'discount' => $quote->discount, 'total' => $quote->total, 'lines' => $quote->lines]);
    }

    public function index(ClientSession $session): JsonResponse
    {
        return response()->json(['orders' => $this->orders->recent($session->user, 50)->map(fn (Order $o): array => $this->present->order($o))]);
    }

    public function store(Request $request, ClientSession $session): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:new,renew,volume,days,location,gift_card'], 'service_id' => ['required_if:type,renew,volume,days,location', 'integer'], 'product_id' => ['required_if:type,new', 'integer'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:50'], 'gb' => ['nullable', 'integer', 'min:1'], 'days' => ['nullable', 'integer', 'min:1'], 'units' => ['required_if:type,volume,days', 'integer', 'min:1'], 'location_id' => ['nullable', 'integer'],
            'server_id' => ['required_if:type,location', 'integer'], 'amount' => ['required_if:type,gift_card', 'integer', 'min:1'], 'coupon' => ['nullable', 'string', 'max:40'], 'name' => ['nullable', 'string', 'max:60'],
        ], [], ['product_id' => 'محصول', 'service_id' => 'سرویس', 'units' => 'مقدار', 'amount' => 'مبلغ']);
        $type = OrderType::from($data['type']);
        if (! $session->isOwner() && ! in_array($type, [OrderType::Renew, OrderType::Volume, OrderType::Days], true)) {
            throw new ApiException('خرید سرویس تازه فقط با حساب اصلی مشتری ممکن است.', 'owner_only', 403);
        }
        if ($type === OrderType::GiftCard && ! setting('wallet.gift_sale', true)) {
            throw new ApiException(bt('service.not_allowed'), 'disabled');
        }
        $user = $session->user;
        $service = in_array($type, [OrderType::New, OrderType::GiftCard], true) ? null : $session->service((int) $data['service_id']);
        $order = match (true) {
            $type === OrderType::New || $service === null => $type === OrderType::GiftCard ? $this->service->giftCard($user, (int) $data['amount']) : $this->checkout->buy($user, $data),
            $type === OrderType::Renew => $this->checkout->renew($user, $service, $data), $type === OrderType::Location => $this->checkout->move($user, $service, (int) $data['server_id']),
            default => $this->checkout->addon($user, $service, $type->value, $data),
        };

        return response()->json(['order' => $this->present->checkout($order->setRelation('user', $user), $session->isOwner())], 201);
    }

    public function show(ClientSession $session, int $id): JsonResponse
    {
        return response()->json(['order' => $this->present->checkout($this->find($session, $id), $session->isOwner())]);
    }

    public function invoice(ClientSession $session, InvoicePdf $invoice, int $id): Response
    {
        $order = $this->find($session, $id);
        if (! $invoice->available($order)) {
            throw ApiException::notFound('فاکتور این سفارش');
        }

        return response($invoice->render($order), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$invoice->name($order).'"']);
    }

    /** مرورگر داخلی تلگرام فایل را ذخیره نمی‌کند؛ مینی‌اپ این لینک را در مرورگر گوشی باز می‌کند. */
    public function invoiceLink(ClientSession $session, InvoicePdf $invoice, int $id): JsonResponse
    {
        $order = $this->find($session, $id);
        if (! $invoice->available($order)) {
            throw ApiException::notFound('فاکتور این سفارش');
        }

        return response()->json(['url' => FileController::link('invoice', $order->id), 'expires_in' => FileController::MINUTES * 60]);
    }

    public function coupon(Request $request, ClientSession $session, int $id): JsonResponse
    {
        $data = $request->validate(['coupon' => ['nullable', 'string', 'max:40']]);
        $order = $this->service->applyCoupon($this->pending($session, $id), Fa::normalize((string) ($data['coupon'] ?? '')) ?: null);

        return response()->json(['order' => $this->present->checkout($order, $session->isOwner())]);
    }

    public function cancel(ClientSession $session, int $id): JsonResponse
    {
        $this->service->cancel($this->pending($session, $id));

        return response()->json(['ok' => true]);
    }

    /** method_id خالی یعنی پرداخت از کیف پول. */
    public function pay(Request $request, ClientSession $session, int $id): JsonResponse
    {
        $data = $request->validate(['method_id' => ['nullable', 'integer']]);
        $order = $this->pending($session, $id);
        if (! empty($data['method_id'])) {
            [$payment] = $this->checkout->payWith($order, (int) $data['method_id'], $session->isOwner());

            return response()->json(['payment' => $this->present->payment($payment)], 201);
        }
        if (! $session->isOwner() && $order->total > 0) {
            throw new ApiException('کیف پول فقط با حساب اصلی مشتری در دسترس است. یکی از روش‌های پرداخت را انتخاب کنید.', 'owner_only', 403);
        }
        $order = $this->checkout->payFromWallet($order);

        return response()->json(['order' => $this->present->order($order->refresh()), 'balance' => $session->isOwner() ? (int) $session->user->fresh()?->balance : null]);
    }

    private function find(ClientSession $session, int $id): Order
    {
        $order = $this->orders->own($session->user, $id);
        if ($order === null || (! $session->isOwner() && $order->service_id !== $session->account?->service_id)) {
            throw ApiException::notFound('این سفارش');
        }

        return $order;
    }

    private function pending(ClientSession $session, int $id): Order
    {
        $order = $this->find($session, $id);
        if ($order->status !== OrderStatus::Pending) {
            throw new ApiException(bt('order.closed'), 'order_closed', 409);
        }

        return $order;
    }
}
