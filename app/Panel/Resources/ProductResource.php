<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Core\Support\Fa;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\ServiceStatus;
use App\Exceptions\ShopException;
use App\Models\Bot;
use App\Models\Category;
use App\Models\Inbound;
use App\Models\Product;
use App\Models\ProductClass;
use App\Models\Reseller;
use App\Models\ResellerOffer;
use App\Models\Server;
use App\Models\Service;
use App\Panel\Action;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Filter;
use App\Panel\Resource;
use App\Services\Notify\Notifier;
use App\Services\Resellers\ResellerOffers;
use App\Services\Vpn\InboundService;
use App\Telegram\Support\Screen;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class ProductResource extends Resource
{
    public static function key(): string
    {
        return 'products';
    }

    public static function model(): string
    {
        return Product::class;
    }

    public static function label(): string
    {
        return 'محصول';
    }

    public static function plural(): string
    {
        return 'محصولات';
    }

    public static function permission(): string
    {
        return 'catalog';
    }

    public static function icon(): string
    {
        return 'package';
    }

    public static function color(): string
    {
        return 'orange';
    }

    public static function help(): string
    {
        return 'پلن‌های فروش. هر محصول باید به حداقل یک سرور فعال وصل باشد.';
    }

    public static function sortable(): bool
    {
        return true;
    }

    /** نماینده فقط محصولات خودش را می‌بیند؛ قیمت پایه و سرورها را مدیر تعیین می‌کند. */
    public function query(Builder $query): void
    {
        $query->withCount('servers');
        if (($reseller = $this->ownReseller()) !== null) {
            // محصول‌های خودش + محصول‌های ادمینی که برای این نماینده مجاز‌اند (کاتالوگ کامل یا انتخابی)
            $ids = app(ResellerOffers::class)->catalogIds($reseller);
            $botIds = Bot::query()->where('reseller_id', $reseller->id)->pluck('id')->all();
            $query->where(fn (Builder $w) => $w->where('owner_reseller_id', $reseller->id)
                ->orWhere(fn (Builder $a) => $a->whereNull('owner_reseller_id')->whereIn('id', $ids)))
                // فروش فقط از ربات‌های خود نماینده شمرده می‌شود
                ->withCount(['orders as my_sold_count' => fn (Builder $o) => $o->where('type', OrderType::New)->where('status', OrderStatus::Completed)->whereIn('bot_id', $botIds)]);
        }
    }

    /** محصول نماینده وقتی قابل فروش است که حداقل یکی از سرورهایش در سرورهای مجاز نماینده باشد. */
    private function sellable(Product $product): bool
    {
        if ($product->owner_reseller_id === null) {
            return true;
        }
        $ids = array_map('intval', (array) (Reseller::query()->find($product->owner_reseller_id)?->server_ids ?? []));

        return $ids !== [] && $product->servers()->whereIn('servers.id', $ids)->exists();
    }

    private function isAdminProductForReseller(Product $product): bool
    {
        return $product->owner_reseller_id === null && $this->ownReseller() !== null;
    }

    private function denyAdminProduct(Product $product): void
    {
        if ($this->isAdminProductForReseller($product)) {
            throw new ShopException('این محصول از ادمین است و فقط قیمت فروش خودتان را می‌توانید تعیین کنید.');
        }
    }

    public function duplicableRecord(Model $record): bool
    {
        if ($record instanceof Product && $this->isAdminProductForReseller($record)) {
            return false;
        }

        return $this->canCreate();
    }

    /** وقتی کاتالوگ ادمین برای نماینده روشن است، ساخت محصول غیرفعال است؛ فقط محصول‌های ادمین قیمت‌گذاری می‌شوند. */
    public function canCreate(): bool
    {
        $reseller = $this->ownReseller();
        if ($reseller === null) {
            return parent::canCreate();
        }

        return ! $reseller->mirror_catalog && $reseller->own_products_enabled;
    }

    /** قیمت نمایش‌داده‌شده در فهرست؛ برای محصول ادمین، قیمت پایه‌ی همان نماینده. */
    private function listPrice(Product $p): int
    {
        if ($p->type === 'custom') {
            return (int) ($p->custom['gb_price'] ?? 0);
        }
        if (($reseller = $this->ownReseller()) !== null && $p->owner_reseller_id === null) {
            return app(ResellerOffers::class)->cost($reseller, $p) ?? (int) $p->price;
        }

        return $p->onSale() ? (int) $p->sale_price : $p->price;
    }

    public function toggle(Model $record, bool $active): void
    {
        if ($record instanceof Product) {
            $this->denyAdminProduct($record);
        }
        parent::toggle($record, $active);
    }

    /** @return array<int, string> ربات‌های این نماینده برای انتخاب در عملیات */
    private function resellerBotOptions(): array
    {
        $reseller = $this->ownReseller();
        if ($reseller === null) {
            return [];
        }

        return Bot::query()->where('reseller_id', $reseller->id)->orderBy('id')->get()->mapWithKeys(fn (Bot $b): array => [$b->id => '@'.$b->username])->all();
    }

    /** وضعیت فروش برای نمایش در فهرست؛ برای محصول ادمین، قیمت نماینده در هر ربات. */
    private function sellLabel(Product $product): string
    {
        $reseller = $this->ownReseller();
        if ($product->owner_reseller_id !== null || $reseller === null) {
            return $this->sellable($product) ? 'قابل فروش' : 'غیرقابل فروش (بدون سرور مجاز)';
        }
        $serverIds = array_map('intval', (array) ($reseller->server_ids ?? []));
        if ($serverIds === [] || ! $product->servers()->whereIn('servers.id', $serverIds)->exists()) {
            return 'غیرقابل فروش (بدون سرور مجاز)';
        }
        $resolver = app(ResellerOffers::class);
        $offers = ResellerOffer::query()->where('product_id', $product->id)->get()->keyBy('bot_id');
        $parts = Bot::query()->where('reseller_id', $reseller->id)->orderBy('id')->get()->map(function (Bot $b) use ($resolver, $reseller, $offers, $product): string {
            $price = $resolver->priceFor($reseller, $offers->get($b->id), $product);

            return '@'.$b->username.': '.($price === null ? 'بدون قیمت' : Fa::money($price));
        })->all();

        return $parts === [] ? 'ربات ندارید' : implode(' · ', $parts);
    }

    private function ownReseller(): ?Reseller
    {
        $admin = $this->admin();
        if ($admin === null || ($admin->bot_ids ?? []) === []) {
            return null;
        }

        return Reseller::query()->where('admin_id', $admin->id)->first();
    }

    public function fields(?Model $record): array
    {
        if ($record instanceof Product && $this->isAdminProductForReseller($record)) {
            return []; // محصول ادمین برای نماینده فقط از طریق «قیمت فروش من» و روشن/خاموش تغییر می‌کند
        }
        $fields = $this->allFields($record);
        if ($this->ownReseller() === null) {
            return $fields;
        }
        $hidden = ['servers', 'cost', 'price_usd', 'options.flow'];

        return array_values(array_filter($fields, fn (Field $f): bool => ! in_array($f->name, $hidden, true)));
    }

    /** @return list<Field> */
    private function allFields(?Model $record): array
    {
        $fixed = ['volume', 'time', 'unlimited', 'test', 'dedicated'];

        return [
            Field::text('name', 'نام محصول')->required()->rules('max:100')->placeholder('۳۰ گیگ یک‌ماهه'), Field::select('type', 'نوع پلن', Product::TYPES)->required()->default('volume'), Field::relation('product_class_id', 'کلاس', ProductClass::class)->placeholder('بدون کلاس')->help('هزینه‌ی نماینده از قیمت پایه‌ی همین کلاس و حجم محاسبه می‌شود.'),
            Field::relation('category_id', 'دسته', Category::class)->required()->default($record === null && Category::query()->count() === 1 ? Category::query()->value('id') : null), Field::gb('volume_bytes', 'حجم')->suffix('گیگابایت')->default(0)->showIf('type', 'volume', 'test', 'dedicated')->help('صفر یعنی نامحدود'),
            Field::number('days', 'مدت')->suffix('روز')->default(30)->showIf('type', ...$fixed)->help('صفر یعنی نامحدود'), Field::number('device_limit', 'محدودیت دستگاه همزمان')->default(0)->help('صفر یعنی بدون محدودیت. فقط در پنل‌هایی که پشتیبانی می‌کنند اعمال می‌شود.'),
            Field::money('price', 'قیمت')->default(0)->showIf('type', 'volume', 'time', 'unlimited', 'dedicated', 'test')->suffix('تومان'),
            Field::money('custom.gb_price', 'قیمت هر گیگ')->showIf('type', 'custom')->required()->suffix('تومان'), Field::money('custom.day_price', 'قیمت هر روز')->showIf('type', 'custom')->default(0)->suffix('تومان'),
            Field::number('custom.min_gb', 'حداقل حجم')->showIf('type', 'custom')->default(5)->suffix('گیگ'), Field::number('custom.max_gb', 'حداکثر حجم')->showIf('type', 'custom')->default(500)->suffix('گیگ'),
            Field::number('custom.min_days', 'حداقل مدت')->showIf('type', 'custom')->default(30)->suffix('روز'), Field::number('custom.max_days', 'حداکثر مدت')->showIf('type', 'custom')->default(365)->suffix('روز'),
            Field::make('servers', 'servers', 'سرورها')->rules('array', 'max:200')->virtual()->full()->tab('سرورها')->help('سرویس روی یکی از این سرورها ساخته می‌شود. اگر چند Inbound انتخاب نشود، اولین Inbound سرور استفاده می‌شود.')->with('servers', $this->serverOptions()),
            Field::toggle('options.start_on_first_use', 'زمان از اولین اتصال شروع شود')->tab('سرورها'), Field::select('options.flow', 'Flow', ['' => 'طبق تنظیم سرور', 'xtls-rprx-vision' => 'xtls-rprx-vision'])->default('')->tab('سرورها'),
            Field::money('sale_price', 'قیمت فروش ویژه')->tab('تخفیف')->suffix('تومان')->rules('nullable'), Field::date('sale_from', 'شروع فروش ویژه')->tab('تخفیف'), Field::date('sale_until', 'پایان فروش ویژه')->tab('تخفیف'),
            Field::repeater('quantity_discounts', 'تخفیف پلکانی تعداد', [Field::number('min', 'از چند عدد')->required()->rules('min:2'), Field::number('percent', 'درصد تخفیف')->required()->rules('max:100')])->tab('تخفیف')->full(),
            Field::decimal('price_usd', 'قیمت ارزی (تتر)')->tab('قیمت پیشرفته')->help('اگر پر شود، قیمت تومانی با نرخ لحظه‌ای تتر حساب می‌شود.'), Field::money('cost', 'هزینه خرید شما')->default(0)->tab('قیمت پیشرفته')->suffix('تومان')->help('برای محاسبه سود در گزارش‌ها'),
            Field::money('options.gb_price', 'قیمت هر گیگ اضافه')->tab('قیمت پیشرفته')->suffix('تومان')->help('خالی یعنی طبق تنظیمات عمومی'), Field::money('options.day_price', 'قیمت هر روز اضافه')->tab('قیمت پیشرفته')->suffix('تومان'),
            Field::number('stock', 'موجودی')->tab('محدودیت‌ها')->help('خالی یعنی نامحدود'), Field::number('max_per_user', 'سقف خرید هر کاربر')->tab('محدودیت‌ها')->help('خالی یعنی نامحدود'),
            Field::select('audience', 'چه کسانی ببینند', ['all' => 'همه', 'reseller' => 'فقط نمایندگان'])->default('all')->tab('محدودیت‌ها'), $this->botField()->tab('محدودیت‌ها'),
            Field::textarea('description', 'توضیح')->full()->rules('max:1500'), ...Field::schedule(),
        ];
    }

    /**
     * همه پلن‌های همه سرورها برای انتخاب در یک منو. کلید «شناسه‌سرور:شناسه‌پلن» است.
     *
     * @return array<string,string>
     */
    private function plansOptions(): array
    {
        $options = [];
        $reseller = $this->ownReseller();
        $servers = Server::query()->with(['inbounds' => fn ($q) => $q->whereNull('missing_at')->orderBy('sort')->orderBy('id')])
            // نماینده فقط روی سرورهای مجازش محصول می‌سازد؛ بدون سرور مجاز، محصول ساخته می‌شود ولی فروخته نمی‌شود
            ->when($reseller !== null, fn ($q) => $q->whereIn('id', array_map('intval', $reseller->server_ids ?? [])))
            ->orderBy('sort')->limit(300)->get();
        foreach ($servers as $server) {
            foreach ($server->inbounds as $inbound) {
                $state = $inbound->sells() ? '' : ' (خاموش)';
                $options[$server->id.':'.$inbound->remote_id] = $server->name.' · '.($inbound->name ?: $inbound->remote_id).' · '.(string) $inbound->protocol.$state;
            }
        }

        return $options;
    }

    /** @return list<array<string,mixed>> */
    private function serverOptions(): array
    {
        return array_values(Server::query()->with(['location', 'inbounds' => fn ($q) => $q->whereNull('missing_at')->orderBy('sort')->orderBy('id')])->orderBy('sort')->limit(300)->get()->map(function (Server $s): array {
            $types = array_column((array) ($s->structure['inbounds'] ?? []), 'id', 'id');

            return ['id' => $s->id, 'name' => $s->name, 'location' => $s->location?->label(), 'active' => $s->is_active, 'inbounds' => $s->inbounds->map(fn (Inbound $i): array => ['id' => $types[$i->remote_id] ?? $i->remote_id, 'name' => $i->name, 'protocol' => (string) $i->protocol, 'off' => ! $i->sells()])->all(), 'label' => $s->structure['label'] ?? 'Inbound'];
        })->all());
    }

    public function extraValues(?Model $record): array
    {
        /** @var Product|null $record */
        return ['servers' => $record === null ? [] : $record->servers()->get()->map(fn (Server $s): array => ['id' => $s->id, 'inbounds' => InboundService::chosen($s->getRelationValue('pivot'))])->all()];
    }

    public function saving(array $data, ?Model $record): array
    {
        if (($reseller = $this->ownReseller()) !== null && $record !== null && (int) $record->getAttribute('owner_reseller_id') !== $reseller->id) {
            throw new ShopException('این محصول از ادمین است و قابل ویرایش نیست. قیمت فروش خودتان را از عملیات «قیمت فروش من» ثبت کنید.');
        }
        $type = $data['type'] ?? $record?->getAttribute('type');
        if ($type === 'unlimited' || $type === 'time') {
            $data['volume_bytes'] = 0;
        }
        // نماینده فقط محصول خودش را می‌سازد/ویرایش می‌کند؛ هزینه‌اش همیشه از قیمت پایه‌ی کلاس او محاسبه می‌شود
        $reseller = $this->ownReseller();
        if ($reseller !== null && ! $reseller->own_products_enabled) {
            throw new ShopException('ساخت و ویرایش محصول اختصاصی برای شما توسط مدیر غیرفعال شده است.');
        }
        if ($reseller !== null && ($record === null || (int) $record->getAttribute('owner_reseller_id') === $reseller->id)) {
            if ($record === null) {
                $data['owner_reseller_id'] = $reseller->id;
            }
            $volume = (int) ($data['volume_bytes'] ?? $record?->getAttribute('volume_bytes') ?? 0);
            $classId = array_key_exists('product_class_id', $data) ? $data['product_class_id'] : $record?->getAttribute('product_class_id');
            $classId = $classId === null || $classId === '' ? null : (int) $classId;
            $cost = $reseller->baseCost($volume, $classId);
            if ($cost === null) {
                throw new ShopException('برای ساخت محصول، کلاس و حجم (بیشتر از صفر) را انتخاب کنید. همچنین ادمین باید قیمت پایه‌ی آن کلاس را برای شما تعیین کرده باشد.');
            }
            $data['cost'] = $cost;
        }
        if (($data['sale_price'] ?? null) === 0) {
            $data['sale_price'] = null;
        }
        if (isset($data['quantity_discounts']) && $data['quantity_discounts'] === []) {
            $data['quantity_discounts'] = null;
        }

        return $data;
    }

    public function saved(Model $record, array $input, bool $created): void
    {
        if ($created && $record->getAttribute('owner_reseller_id') !== null) {
            $owner = (string) Reseller::query()->whereKey($record->getAttribute('owner_reseller_id'))->value('title');
            $product = (string) $record->getAttribute('name');
            app(Notifier::class)->admins(null, 'resellers', fn (): Screen => Screen::make(bt('admin.note_reseller_product', ['reseller' => $owner, 'product' => $product])));
        }
        if (! array_key_exists('servers', $input)) {
            return;
        }
        $sync = [];
        foreach ((array) $input['servers'] as $row) {
            $id = (int) (is_array($row) ? ($row['id'] ?? 0) : $row);
            if ($id > 0) {
                $sync[$id] = ['inbounds' => is_array($row) && ! empty($row['inbounds']) ? json_encode(array_values((array) $row['inbounds'])) : null];
            }
        }
        /** @var Product $record */
        $record->servers()->sync(array_intersect_key($sync, array_flip(Server::query()->whereKey(array_keys($sync))->pluck('id')->all())));
    }

    public function duplicated(Model $copy, Model $original): void
    {
        if (! $copy instanceof Product || ! $original instanceof Product) {
            return;
        }
        foreach ($original->servers()->get() as $server) {
            $copy->servers()->attach($server->id, ['inbounds' => $server->getRelationValue('pivot')?->getAttribute('inbounds')]);
        }
    }

    public function notDuplicated(): array
    {
        return ['sold_count', 'category', 'servers_count'];
    }

    public function columns(): array
    {
        return [
            Column::text('name', 'نام')->sortable(), Column::badge('type', 'نوع', array_map(fn (string $l): array => [$l, 'orange'], Product::TYPES))->secondary(), Column::text('category', 'دسته')->value(fn (Product $p): ?string => $p->category?->name),
            Column::text('spec', 'مشخصات')->value(fn (Product $p): string => $p->type === 'custom' ? 'دلخواه' : Fa::volume($p->volume_bytes).' • '.Fa::days($p->days)),
            Column::text('sellable', 'وضعیت فروش')->value(fn (Product $p): string => $this->sellLabel($p))->secondary(), Column::money('price', 'قیمت')->sortable()->value(fn (Product $p): int => $this->listPrice($p)),
            Column::badge('servers_count', 'سرور', ['0' => ['بدون سرور', 'rose']])->value(fn (Product $p): string => (string) $p->servers_count), ...($this->ownReseller() === null ? [Column::number('sold_count', 'فروش')->sortable()->secondary()] : [Column::number('my_sold_count', 'فروش من')->value(fn (Product $p): int => (int) $p->my_sold_count)->secondary()]), Column::text('stock', 'موجودی')->value(fn (Product $p): string => $p->stock === null ? '∞' : Fa::digits($p->stock))->secondary(), $this->botColumn(),
        ];
    }

    public function with(): array
    {
        return ['bot', 'category'];
    }

    public function filters(): array
    {
        return [Filter::make('category_id', 'دسته', fn (): array => Category::query()->limit(300)->pluck('name', 'id')->all()), Filter::make('type', 'نوع', Product::TYPES), Filter::make('server', 'سرور', fn (): array => Server::query()->limit(300)->pluck('name', 'id')->all(), fn ($q, string $v) => $q->whereHas('servers', fn ($s) => $s->where('servers.id', $v))), $this->botFilter()];
    }

    /** نماینده: محدودیت ربات روی محصول‌ها را خود ProductResource (مالکیت و کاتالوگ مجاز) اعمال می‌کند؛ محصول ادمین bot_id ندارد. */
    public function bypassesBotScope(): bool
    {
        return $this->ownReseller() !== null;
    }

    /** نماینده محصول ادمین را نمی‌تواند حذف کند. */
    public function trash(Model $record): void
    {
        if (($reseller = $this->ownReseller()) !== null && (int) $record->getAttribute('owner_reseller_id') !== $reseller->id) {
            throw new ShopException('محصول ادمین را نمی‌توانید حذف کنید.');
        }
        parent::trash($record);
    }

    public function actions(): array
    {
        return [
            Action::make('myprice', 'قیمت فروش من', 'tag', function (Product $p, array $in): string {
                $reseller = $this->ownReseller() ?? throw new ShopException('فقط نماینده می‌تواند قیمت فروش تعیین کند.');
                $bot = Bot::query()->where('reseller_id', $reseller->id)->find((int) $in['bot_id']) ?? throw new ShopException('ربات نامعتبر است.');
                $resolver = app(ResellerOffers::class);
                if (($in['percent'] ?? '') !== '' && $in['percent'] !== null) {
                    $resolver->setPercent($reseller, $bot, $p, (int) $in['percent']);

                    return 'درصد سود ثبت شد.';
                }
                if (! empty($in['price'])) {
                    $resolver->setPrice($reseller, $bot, $p, (int) $in['price']);

                    return 'قیمت فروش ثبت شد.';
                }

                throw new ShopException('درصد سود یا قیمت فروش را وارد کنید.');
            })->visible(fn (Product $p): bool => $this->isAdminProductForReseller($p))
                ->fields(
                    Field::select('bot_id', 'ربات', $this->resellerBotOptions())->required(),
                    Field::decimal('percent', 'درصد سود نسبت به هزینه')->rules('min:0|max:1000')->help('مثلاً ۱۵ یعنی ۱۵٪ بالاتر از هزینه‌ی پایه. اگر این را وارد کنید، قیمت ثابت نادیده گرفته می‌شود.'),
                    Field::money('price', 'یا قیمت ثابت')->suffix('تومان')->help('به تومان؛ باید بالاتر از هزینه‌ی پایه باشد.'),
                ),
            Action::make('myswitch', 'روشن/خاموش در ربات', 'power', function (Product $p, array $in): string {
                $reseller = $this->ownReseller() ?? throw new ShopException('فقط نماینده می‌تواند این کار را کند.');
                $bot = Bot::query()->where('reseller_id', $reseller->id)->find((int) $in['bot_id']) ?? throw new ShopException('ربات نامعتبر است.');
                $offer = app(ResellerOffers::class)->toggle($reseller, $bot, $p);

                return $offer->is_active ? 'در ربات روشن شد.' : 'در ربات خاموش شد.';
            })->visible(fn (Product $p): bool => $this->isAdminProductForReseller($p))
                ->fields(Field::select('bot_id', 'ربات', $this->resellerBotOptions())->required()),
            Action::make('price', 'تغییر قیمت', 'currency-circle-dollar', function (Product $p, array $in): string {
                $this->denyAdminProduct($p);
                $factor = 1 + ((float) $in['percent'] * ($in['direction'] === 'down' ? -1 : 1)) / 100;
                $round = max(1, (int) ($in['round'] ?? 1000));
                $new = fn (?int $v): ?int => $v === null ? null : max(0, (int) (round($v * $factor / $round) * $round));
                $p->update(['price' => $new($p->price), 'sale_price' => $new($p->sale_price), ...($p->type === 'custom' ? ['custom' => [...($p->custom ?? []), 'gb_price' => $new((int) ($p->custom['gb_price'] ?? 0)), 'day_price' => $new((int) ($p->custom['day_price'] ?? 0))]] : [])]);

                return 'قیمت تغییر کرد.';
            })->visible(fn (Product $p): bool => ! $this->isAdminProductForReseller($p))->fields(Field::select('direction', 'جهت', ['up' => 'افزایش', 'down' => 'کاهش'])->required()->default('up'), Field::decimal('percent', 'درصد')->required()->rules('max:90'), Field::number('round', 'گرد کردن به')->default(1000)->suffix('تومان'))->bulk(true),
            Action::make('plan', 'انتخاب پلن از سرور', 'list-checks', function (Product $p, array $in): string {
                $this->denyAdminProduct($p);
                $byServer = [];
                foreach ((array) ($in['plans'] ?? []) as $key) {
                    [$serverId, $remote] = array_pad(explode(':', (string) $key, 2), 2, '');
                    if ((int) $serverId > 0 && $remote !== '') {
                        $byServer[(int) $serverId][] = $remote;
                    }
                }
                $sync = [];
                foreach ($byServer as $serverId => $remotes) {
                    $sync[$serverId] = ['inbounds' => json_encode(array_values(array_unique($remotes)))];
                }
                $p->servers()->sync($sync);

                return $sync === [] ? 'اتصال محصول به سرورها برداشته شد.' : 'محصول روی پلن‌های انتخابی ساخته می‌شود.';
            })->visible(fn (Product $p): bool => ! $this->isAdminProductForReseller($p))->fields(Field::multi('plans', 'پلن‌های سرور', fn (): array => $this->plansOptions())->required())->confirm('سرورهای قبلی این محصول با انتخاب جدید جایگزین می‌شوند. ادامه می‌دهید؟'),
            Action::make('attach', 'وصل کردن به سرور', 'hard-drives', function (Product $p, array $in): string {
                $this->denyAdminProduct($p);
                $p->servers()->syncWithoutDetaching([(int) $in['server_id']]);

                return 'سرور وصل شد.';
            })->visible(fn (Product $p): bool => ! $this->isAdminProductForReseller($p))->fields(Field::relation('server_id', 'سرور', Server::class)->required())->bulk(true),
        ];
    }

    public function dependents(Model $record): array
    {
        return ['سرویس فعال' => Service::query()->where('product_id', $record->getKey())->whereIn('status', [ServiceStatus::Active, ServiceStatus::OnHold, ServiceStatus::Pending])->count()];
    }

    public function moveTargets(Model $record): array
    {
        return Product::query()->whereKeyNot($record->getKey())->where('type', '!=', 'test')->limit(300)->pluck('name', 'id')->all();
    }

    /** سرویس‌ها فقط از نظر پلن تمدید منتقل می‌شوند؛ حجم و زمان فعلی‌شان عوض نمی‌شود. */
    public function move(Model $record, int $targetId): void
    {
        Service::query()->where('product_id', $record->getKey())->update(['product_id' => $targetId]);
    }
}
