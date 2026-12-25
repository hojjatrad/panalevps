<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Rest;

use App\Core\Support\Fa;
use App\Exceptions\ApiException;
use App\Http\Presenters\ClientPresenter;
use App\Http\Presenters\RestPresenter;
use App\Models\Product;
use App\Models\Service;
use App\Models\User;
use App\Services\Integrations\ApiContext;
use App\Services\Integrations\ExternalShop;
use App\Services\Orders\InvoicePdf;
use App\Services\Orders\Storefront;
use App\Services\Vpn\SelfCare;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** فروش از راه سایت یا پنل نماینده: محصولات با قیمت همین کلید، سفارش یکتا و سرویس‌ها. */
final class ShopController
{
    /** شماره سفارش سایت؛ پیشوند u12: برای کلیدهای نمایندگان نگه داشته شده است */
    private const REF = 'regex:~^(?!u\d+:)[A-Za-z0-9][A-Za-z0-9_.:#/-]{0,79}$~';

    public function __construct(private readonly RestPresenter $present, private readonly ClientPresenter $client, private readonly ExternalShop $shop) {}

    public function products(ApiContext $api, Storefront $store): JsonResponse
    {
        $viewer = $this->viewer($api);

        return response()->json(['products' => $store->all($viewer)->merge($store->tests($viewer))->unique('id')->map(fn (Product $p): array => $this->client->product($viewer, $p, true))->values()]);
    }

    public function invoice(ApiContext $api, InvoicePdf $invoice, string $ref): Response
    {
        $order = $this->shop->order($api, $ref) ?? throw ApiException::notFound('این سفارش');
        if (! $invoice->available($order)) {
            throw ApiException::notFound('فاکتور این سفارش');
        }

        return response($invoice->render($order), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$invoice->name($order).'"']);
    }

    public function saveCustomer(Request $request, ApiContext $api): JsonResponse
    {
        $this->storeOnly($api);
        $data = $request->validate(['id' => ['required', 'string', 'max:100'], 'name' => ['nullable', 'string', 'max:110'], 'phone' => ['nullable', 'string', 'max:20']], [], ['id' => 'شناسه مشتری', 'name' => 'نام', 'phone' => 'تلفن']);
        $user = $this->shop->customer($api, ['id' => (string) $data['id'], 'name' => $data['name'] ?? null, 'phone' => $data['phone'] ?? null]);

        return response()->json(['customer' => $this->present->customer($user)], $user->wasRecentlyCreated ? 201 : 200);
    }

    public function customer(ApiContext $api, string $customer): JsonResponse
    {
        $this->storeOnly($api);

        return response()->json(['customer' => $this->present->customer($this->shop->findCustomer($api, $customer))]);
    }

    /** ثبت، پرداخت و تحویل در یک درخواست. تکرار همان ref همان سفارش را برمی‌گرداند. */
    public function order(Request $request, ApiContext $api): JsonResponse
    {
        $data = $request->validate([
            'ref' => ['required', 'string', self::REF], 'type' => ['nullable', 'in:new,renew,volume,days'], 'product_id' => ['required_without:service_id', 'nullable', 'integer'], 'service_id' => ['required_if:type,renew,volume,days', 'nullable', 'integer'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:50'], 'gb' => ['nullable', 'integer', 'min:1'], 'days' => ['nullable', 'integer', 'min:1'], 'units' => ['required_if:type,volume,days', 'nullable', 'integer', 'min:1'], 'location_id' => ['nullable', 'integer'],
            'name' => ['nullable', 'string', 'max:60'], 'coupon' => ['nullable', 'string', 'max:40'], 'amount' => ['nullable', 'integer', 'min:0', 'max:1000000000'], 'wait' => ['nullable', 'integer', 'min:0', 'max:25'],
            'customer' => ['nullable', 'array'], 'customer.id' => ['required_with:customer', 'string', 'max:100'], 'customer.name' => ['nullable', 'string', 'max:110'], 'customer.phone' => ['nullable', 'string', 'max:20'],
        ], ['ref.regex' => 'شماره سفارش فقط حروف انگلیسی، عدد و نشانه‌های _ . : # / - می‌پذیرد.'], ['ref' => 'شماره سفارش سایت', 'product_id' => 'محصول', 'service_id' => 'سرویس', 'units' => 'مقدار', 'customer.id' => 'شناسه مشتری']);
        if ($api->reseller() !== null && (isset($data['amount']) || isset($data['customer']))) {
            throw new ApiException('کلید نماینده با قیمت نمایندگی از کیف پول خودش خرید می‌کند؛ amount و customer نفرستید.', 'not_for_reseller');
        }
        [$order, $created] = $this->shop->place($api, $data);
        $order = $this->shop->deliver($order, (int) ($data['wait'] ?? 10));

        return response()->json(['order' => $this->present->order($order)], $created ? 201 : 200);
    }

    public function showOrder(ApiContext $api, string $ref): JsonResponse
    {
        return response()->json(['order' => $this->present->order($this->shop->order($api, $ref) ?? throw ApiException::notFound('این سفارش'))]);
    }

    public function services(Request $request, ApiContext $api): JsonResponse
    {
        $data = $request->validate(['customer' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1']]);
        $api->reseller() === null || empty($data['customer']) || throw new ApiException('کلید نماینده مشتری جدا ندارد.', 'not_for_reseller');
        $page = $this->shop->services($api, $data['customer'] ?? null)->orderByDesc('id')->paginate(50);

        return response()->json(['services' => array_map(fn (Service $s): array => [...$this->client->service($s), 'customer' => $s->user->external_id], $page->items()), 'page' => $page->currentPage(), 'pages' => $page->lastPage(), 'total' => $page->total()]);
    }

    public function service(ApiContext $api, SelfCare $care, int $id): JsonResponse
    {
        $service = $this->shop->service($api, $id);
        $live = $care->fresh($service);

        return response()->json(['service' => $this->present->service($service), 'stale' => ! $live]);
    }

    public function serviceAction(Request $request, ApiContext $api, SelfCare $care, int $id): JsonResponse
    {
        $data = $request->validate(['action' => ['required', 'in:enable,disable,revoke,rename'], 'name' => ['required_if:action,rename', 'nullable', 'string', 'max:60']], [], ['action' => 'کار', 'name' => 'نام']);
        $service = $this->shop->service($api, $id);
        $service = match ($data['action']) {
            'revoke' => $care->revoke($service), 'rename' => $care->rename($service, Fa::normalize((string) $data['name'])), default => $care->toggle($service, $data['action'] === 'enable'),
        };

        return response()->json(['service' => $this->present->service($service)]);
    }

    /** خریداری که قیمت‌ها از دید او حساب می‌شود: خود نماینده یا یک مشتری عادی ربات. */
    private function viewer(ApiContext $api): User
    {
        $guest = new User(['bot_id' => $api->bot()->id]);
        $guest->id = 0;

        return $api->reseller() ?? $guest->setRelation('bot', $api->bot());
    }

    private function storeOnly(ApiContext $api): void
    {
        if ($api->reseller() !== null) {
            throw new ApiException('مشتری فقط با کلید فروشگاه ثبت می‌شود؛ سرویس‌های کلید نماینده در حساب خود او ساخته می‌شوند.', 'not_for_reseller');
        }
    }
}
