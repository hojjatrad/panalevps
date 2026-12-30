<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Core\Support\Fa;
use App\Models\Bot;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Services\Orders\PricingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** قیمت‌های اختصاصی هر ربات در یک جدول؛ برای نماینده قیمت عمده هم کنار قیمت فروشش دیده می‌شود. */
final class PriceController extends Controller
{
    public function show(Request $request, PricingService $pricing): Response
    {
        $this->need('discounts.view');
        abort_if($this->admin()->isReseller(), 403);
        $bots = $this->bots();
        $bot = Bot::query()->find($request->integer('bot') ?: array_key_first($bots));
        if ($bot === null) {
            return Inertia::render('Prices/Index', ['bots' => $bots, 'bot' => null, 'rows' => [], 'can_edit' => false, 'wholesale' => false]);
        }
        $this->needBot($bot->id);
        $own = ProductPrice::query()->where('bot_id', $bot->id)->whereNull('tier_id')->get()->keyBy('product_id');

        return Inertia::render('Prices/Index', [
            'bots' => $bots, 'bot' => $bot->id, 'wholesale' => $bot->isReseller(), 'can_edit' => $this->admin()->allowed('discounts.edit'),
            'rows' => Product::query()->with('category')->active()->forBot($bot->id)->orderBy('category_id')->orderBy('sort')->limit(500)->get()->map(fn (Product $p): array => [
                'id' => $p->id, 'name' => $p->name, 'category' => $p->category?->name, 'spec' => $p->type === 'custom' ? 'دلخواه' : Fa::volume($p->volume_bytes).' • '.Fa::days($p->days), 'type' => $p->type, 'base' => $p->type === 'custom' ? null : $p->price,
                'wholesale' => $bot->isReseller() && $p->type !== 'custom' ? $pricing->wholesale($bot, $p) : null, 'price' => $own[$p->id]->price ?? null, 'hidden' => (bool) ($own[$p->id]->is_hidden ?? false),
            ])->all(),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $this->need('discounts.edit');
        abort_if($this->admin()->isReseller(), 403);
        $data = $request->validate(['bot' => ['required', 'integer', 'exists:bots,id'], 'rows' => ['required', 'array', 'max:500'], 'rows.*.id' => ['required', 'integer', 'exists:products,id'], 'rows.*.price' => ['nullable', 'integer', 'min:0', 'max:100000000000'], 'rows.*.hidden' => ['boolean']], [], ['rows.*.price' => 'قیمت']);
        $this->needBot((int) $data['bot']);
        foreach ($data['rows'] as $row) {
            $key = ['bot_id' => (int) $data['bot'], 'product_id' => (int) $row['id'], 'tier_id' => null];
            if ($row['price'] === null && empty($row['hidden'])) {
                ProductPrice::query()->where($key)->get()->each->delete();
            } else {
                ProductPrice::query()->updateOrCreate($key, ['price' => $row['price'], 'is_hidden' => (bool) ($row['hidden'] ?? false)]);
            }
        }

        return back()->with('message', 'قیمت‌ها ذخیره شد و همین حالا در ربات اعمال می‌شود.');
    }
}
