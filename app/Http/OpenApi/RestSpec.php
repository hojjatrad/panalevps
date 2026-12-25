<?php

declare(strict_types=1);

namespace App\Http\OpenApi;

use App\Models\Admin;
use App\Models\Role;
use App\Panel\Action;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use App\Panel\ResourceRegistry;
use App\Services\Integrations\WebhookDispatcher;
use Illuminate\Support\Str;

/** مستندات REST API. بخش فروش دستی نوشته شده و بخش‌های پنل از روی فیلدهای خودشان ساخته می‌شوند تا همیشه با کد یکی باشند. */
final class RestSpec
{
    private const INTRO = <<<'MD'
با این API می‌توانید از سایت، ربات یا برنامه خودتان سرویس بفروشید و بخش‌های پنل را بخوانید و تغییر دهید.

**ورود:** از پنل، بخش «کلیدهای API» یک کلید بسازید و در هر درخواست در سربرگ `Authorization: Bearer pvk_…` یا `X-Api-Key` بفرستید. هر کلید فقط به بخش‌هایی دسترسی دارد که هنگام ساخت انتخاب کرده‌اید.

**دو نوع کلید فروش:**

- کلید فروشگاه: سایت شما پول را از مشتری گرفته است. سفارش ثبت، در حساب‌ها درآمد حساب و همان لحظه تحویل می‌شود. مشتری را با `customer.id` (شناسه او در سایت شما) معرفی کنید.
- کلید نماینده: هزینه با قیمت نمایندگی از کیف پول خود نماینده کم می‌شود و سرویس‌ها در حساب او می‌مانند.

**سفارش تکراری ساخته نمی‌شود:** شماره سفارش سایت (`ref`) یکتاست. اگر پاسخ نرسید، همان درخواست را با همان `ref` دوباره بفرستید.

**واحدها:** مبلغ‌ها تومان، حجم‌ها بایت (در `fields` بخش‌های پنل، گیگابایت) و زمان‌ها ISO-8601 به وقت UTC هستند.

**سقف درخواست** هر کلید در سربرگ `X-RateLimit-Remaining` می‌آید و پر شدن آن پاسخ `429` می‌دهد. **خطاها** همیشه `message` فارسی و `error` ثابت دارند.
MD;

    /** @return array<string,mixed> */
    public static function document(): array
    {
        $s = new Spec('REST API', '1.0', self::INTRO, url('api/v1'), ['type' => 'http', 'scheme' => 'bearer', 'description' => 'کلید API که از پنل گرفته‌اید (pvk_…)']);
        $denied = [403 => 'این کلید اجازه این کار را ندارد (forbidden) یا آی‌پی آن مجاز نیست (ip_not_allowed)'];
        $s->tag('فروش', 'محصولات، ثبت سفارش یکتا و سرویس‌ها؛ برای سایت و نماینده')->tag('کلید و گزارش');
        self::shop($s, $denied);

        $s->on('get', '/me', ['tag' => 'کلید و گزارش', 'summary' => 'مشخصات همین کلید', 'errors' => $denied, 'returns' => ['name' => 'string', 'abilities' => 'string[]', 'rate_limit' => 'integer', 'expires_at' => 'datetime?', 'bot' => '#Bot?', 'wallet' => '#Wallet?|فقط برای کلید نماینده']]);
        $s->on('get', '/', ['tag' => 'کلید و گزارش', 'summary' => 'بخش‌هایی از پنل که این کلید می‌بیند', 'errors' => $denied, 'returns' => ['sections' => [['key' => 'string', 'label' => 'string', 'url' => 'uri']]]]);
        $s->on('get', '/reports', ['tag' => 'کلید و گزارش', 'summary' => 'خلاصه فروش و وضعیت لحظه‌ای', 'query' => ['period?' => 'enum:today,yesterday,week,month,quarter,year', 'bot?' => 'integer|فقط یک ربات'], 'errors' => $denied, 'returns' => [
            'from' => 'datetime', 'to' => 'datetime', 'summary' => ['sales' => 'integer', 'orders' => 'integer', 'discount' => 'integer', 'cost' => 'integer', 'commission' => 'integer', 'gifts' => 'integer', 'profit' => 'integer', 'deposits' => 'integer', 'refunds' => 'integer', 'users' => 'integer', 'buyers' => 'integer'],
            'now' => ['users' => 'integer', 'services' => 'integer', 'expiring' => 'integer', 'online' => 'integer', 'receipts' => 'integer', 'tickets' => 'integer', 'failed_orders' => 'integer', 'servers_down' => 'integer', 'wallets' => 'integer'],
        ]]);
        $s->schema('Bot', ['id' => 'integer', 'name' => 'string', 'username' => 'string?'])->schema('Wallet', ['balance' => 'integer', 'credit' => 'integer', 'spendable' => 'integer|مبلغی که می‌توان با آن خرید کرد']);

        // مستندات برای هر بخش همه فیلدها را نشان می‌دهد؛ مدیر مجازی هیچ دسترسی واقعی ندارد
        $viewer = (new Admin(['is_active' => true]))->setRelation('role', new Role(['slug' => 'super', 'permissions' => ['*'], 'is_active' => true]));
        foreach (app(ResourceRegistry::class)->all() as $class) {
            $class::inApi() && self::resource($s, app($class)->as($viewer), $denied);
        }
        self::webhooks($s);

        return $s->toArray();
    }

    /** @param array<int,string> $denied */
    private static function shop(Spec $s, array $denied): void
    {
        $client = ClientSpec::document()['components']['schemas'];
        foreach (['Named', 'Location', 'Config', 'Product', 'CustomPlan'] as $name) {
            $s->raw($name, $client[$name]);
        }
        $extend = fn (string $base, array $more): array => ['type' => 'object', 'properties' => [...$client[$base]['properties'], ...Spec::shape($more)['properties']], 'required' => array_values(array_unique([...$client[$base]['required'], ...array_keys($more)]))];
        $s->schema('Customer', ['id' => 'string|شناسه مشتری در سایت شما', 'name' => 'string', 'phone' => 'string?', 'balance' => 'integer', 'telegram_id' => 'string?', 'bot_link' => 'uri?|مشتری با این لینک وارد ربات می‌شود و همه سرویس‌هایش را آنجا هم می‌بیند. بعد از وصل شدن خالی است.', 'created_at' => 'datetime'])
            ->schema('ServiceAccount', ['username' => 'string', 'password' => 'string?', 'active' => 'boolean'])
            ->raw('ShopServiceRow', $extend('Service', ['customer' => 'string?|شناسه مشتری در سایت شما']))
            ->raw('ShopService', $extend('ServiceDetail', ['customer' => 'string?', 'configs' => '#Config[]', 'account' => '#ServiceAccount?|ورود به نرم‌افزار اختصاصی']))
            ->raw('ShopOrder', $extend('Order', ['ref' => 'string?|شماره سفارش سایت شما', 'customer' => '#Customer?', 'note' => 'string?|اگر هنوز تحویل نشده، دلیل آن', 'services' => '#ShopService[]|بعد از تحویل پر می‌شود']));

        $s->on('get', '/shop/products', ['tag' => 'فروش', 'summary' => 'محصولات با قیمت همین کلید', 'returns' => ['products' => '#Product[]'], 'errors' => $denied]);
        $s->on('post', '/shop/customers', ['tag' => 'فروش', 'summary' => 'ثبت یا به‌روزرسانی مشتری سایت', 'description' => 'اختیاری است؛ ثبت سفارش هم مشتری را خودکار می‌سازد. مشتری تازه پاسخ ۲۰۱ می‌گیرد.', 'body' => ['id' => 'string|شناسه مشتری در سایت شما', 'name?' => 'string?', 'phone?' => 'string?'], 'returns' => ['customer' => '#Customer'], 'errors' => $denied + [422 => 'کلید نماینده مشتری جدا ندارد (not_for_reseller)']]);
        $s->on('get', '/shop/customers/{customer}', ['tag' => 'فروش', 'summary' => 'یک مشتری', 'returns' => ['customer' => '#Customer'], 'errors' => $denied]);
        $s->on('post', '/shop/orders', ['tag' => 'فروش', 'summary' => 'ثبت، پرداخت و تحویل سفارش',
            'description' => "سفارش تازه پاسخ ۲۰۱ و سفارش تکراری با همان `ref` پاسخ ۲۰۰ می‌گیرد.\n\nاگر `status` برابر `completed` بود، لینک و کانفیگ‌ها در `services` هستند. اگر `processing` یا `paid` بود، سرور هنوز جواب نداده و خودکار دوباره تلاش می‌شود؛ با `GET /shop/orders/{ref}` یا وب‌هوک `order.completed` نتیجه را بگیرید. اگر ساخت سرویس ناموفق بود (`refunded`)، فرستادن دوباره همین درخواست سفارش تازه‌ای با همان شماره می‌سازد.",
            'body' => [
                'ref' => 'string|شماره یکتای سفارش در سایت شما', 'type?' => 'enum:new,renew,volume,days?|پیش‌فرض new', 'product_id?' => 'integer?|برای new لازم است؛ در renew خالی یعنی همان پلن', 'service_id?' => 'integer?|سرویسی که تمدید می‌شود یا حجم و زمان می‌گیرد', 'quantity?' => 'integer?',
                'gb?' => 'integer?|پلن دلخواه', 'days?' => 'integer?|پلن دلخواه', 'units?' => 'integer?|تعداد گیگ یا روز اضافه', 'location_id?' => 'integer?', 'name?' => 'string?|نام سرویس', 'coupon?' => 'string?',
                'customer?' => ['id' => 'string', 'name?' => 'string?', 'phone?' => 'string?'], 'amount?' => 'integer?|مبلغی که سایت گرفته؛ خالی یعنی قیمت محصول. فقط کلید فروشگاه.', 'wait?' => 'integer?|چند ثانیه برای تحویل صبر شود (۰ تا ۲۵، پیش‌فرض ۱۰)',
            ],
            'sample' => ['ref' => 'wc-1001', 'product_id' => 7, 'customer' => ['id' => 'wp-7', 'name' => 'مینا', 'phone' => '09121234567']],
            'returns' => ['order' => '#ShopOrder'], 'errors' => $denied + [402 => 'موجودی کیف پول نماینده کافی نیست (insufficient_balance)؛ کسری در missing است', 404 => 'سرویس یا مشتری پیدا نشد'],
        ]);
        $s->on('get', '/shop/orders/{ref}/invoice', ['tag' => 'فروش', 'summary' => 'فاکتور PDF سفارش', 'description' => 'فقط وقتی `has_invoice` در سفارش `true` است.', 'binary' => 'application/pdf', 'errors' => $denied]);
        $s->on('get', '/shop/orders/{ref}', ['tag' => 'فروش', 'summary' => 'وضعیت یک سفارش با شماره سایت', 'returns' => ['order' => '#ShopOrder'], 'errors' => $denied]);
        $s->on('get', '/shop/services', ['tag' => 'فروش', 'summary' => 'سرویس‌های فروخته‌شده با این کلید', 'query' => ['customer?' => 'string|فقط سرویس‌های یک مشتری سایت', 'page?' => 'integer'], 'returns' => ['services' => '#ShopServiceRow[]', 'page' => 'integer', 'pages' => 'integer', 'total' => 'integer'], 'errors' => $denied]);
        $s->on('get', '/shop/services/{id}', ['tag' => 'فروش', 'summary' => 'مصرف لحظه‌ای، لینک و کانفیگ', 'returns' => ['service' => '#ShopService', 'stale' => 'boolean|پنل جواب نداد و عددها آخرین مقدار ثبت‌شده‌اند'], 'errors' => $denied]);
        $s->on('post', '/shop/services/{id}', ['tag' => 'فروش', 'summary' => 'خاموش و روشن، تعویض لینک یا تغییر نام', 'body' => ['action' => 'enum:enable,disable,revoke,rename', 'name?' => 'string?|برای rename'], 'returns' => ['service' => '#ShopService'], 'errors' => $denied]);
    }

    /** @param array<int,string> $denied */
    private static function resource(Spec $s, Resource $r, array $denied): void
    {
        $key = $r::key();
        $name = Str::studly($key);
        $tag = $r::plural();
        $s->tag($tag, trim(strip_tags($r::help()).' دسترسی لازم: '.$r::permission().'.view'));
        $path = '/'.$key;
        $record = ['id' => ['type' => 'integer'], 'title' => ['type' => 'string'], ...($r::toggleable() ? ['is_active' => ['type' => 'boolean']] : []), 'info' => ['$ref' => "#/components/schemas/{$name}Info"]];
        $dates = ['created_at' => ['type' => ['string', 'null'], 'format' => 'date-time'], 'updated_at' => ['type' => ['string', 'null'], 'format' => 'date-time'], 'deleted_at' => ['type' => ['string', 'null'], 'format' => 'date-time']];
        $columns = $r->columns();
        $s->raw($name.'Info', self::properties(array_combine(array_map(fn (Column $c): string => $c->name, $columns), array_map(self::column(...), $columns)), 'ستون‌های فهرست پنل، فقط خواندنی'));
        $fields = self::fields($r, false);
        $s->raw($name.'Fields', self::properties($fields, 'فیلدهای قابل ویرایش'));
        $s->raw($name, ['type' => 'object', 'properties' => [...$record, 'fields' => ['$ref' => "#/components/schemas/{$name}Fields"], ...$dates], 'required' => [...array_keys($record)]]);

        $filters = [];
        foreach ($r->filters() as $filter) {
            $filters["filter[{$filter->name}]?"] = 'string|'.$filter->label;
        }
        $sorts = array_values(array_map(fn (Column $c): string => $c->name, array_filter($columns, fn (Column $c): bool => $c->sortColumn() !== null)));
        $s->on('get', $path, ['tag' => $tag, 'summary' => 'فهرست '.$tag, 'errors' => $denied, 'returns' => ['data' => "#{$name}[]", 'page' => 'integer', 'pages' => 'integer', 'per_page' => 'integer', 'total' => 'integer'],
            'query' => ['search?' => 'string|جستجوی متن یا شناسه', ...$filters, ...($r::toggleable() ? ['active?' => 'boolean'] : []), ...($sorts !== [] ? ['sort?' => 'enum:'.implode(',', $sorts), 'dir?' => 'enum:asc,desc'] : []), ...($r::trashable() ? ['trashed?' => 'boolean|سطل زباله'] : []), 'page?' => 'integer', 'per_page?' => 'integer|۵ تا ۲۰۰', 'with?' => 'enum:fields|فیلدهای قابل ویرایش هم در فهرست بیاید'],
        ]);
        $s->on('get', $path.'/schema', ['tag' => $tag, 'summary' => 'فیلدها، فیلترها و گزینه‌های واقعی', 'description' => 'برای ساختن فرم در سیستم دیگر. گزینه‌هایی مثل فهرست دسته‌ها و سرورها اینجاست.', 'returns' => ['section' => 'object'], 'errors' => $denied + [404 => 'پیدا نشد']]);
        $s->on('get', $path.'/{id}', ['tag' => $tag, 'summary' => 'یک '.$r::label(), 'returns' => ['data' => "#{$name}"], 'errors' => $denied]);
        if ($r::creatable()) {
            $s->raw($name.'Input', self::properties(self::fields($r, true), '', array_values(array_map(fn (Field $f): string => $f->name, array_filter($r->fields(null), fn (Field $f): bool => $f->isRequired() && ! isset($f->toArray()['showIf']) && $f->getDefault() === null)))));
            $s->on('post', $path, ['tag' => $tag, 'summary' => 'ساخت '.$r::label(), 'body' => "#{$name}Input", 'status' => 201, 'returns' => ['data' => "#{$name}"], 'errors' => $denied]);
        }
        if ($r::editable()) {
            $s->on('patch', $path.'/{id}', ['tag' => $tag, 'summary' => 'ویرایش '.$r::label(), 'description' => 'فقط فیلدهایی که می‌فرستید تغییر می‌کنند.', 'body' => "#{$name}Fields", 'returns' => ['data' => "#{$name}"], 'errors' => $denied]);
        }
        if ($r::toggleable()) {
            $s->on('post', $path.'/{id}/toggle', ['tag' => $tag, 'summary' => 'خاموش و روشن', 'body' => ['active' => 'boolean'], 'returns' => ['data' => "#{$name}"], 'errors' => $denied]);
        }
        if ($r::deletable()) {
            $s->on('delete', $path.'/{id}', ['tag' => $tag, 'summary' => 'حذف', 'description' => $r::trashable() ? 'به سطل زباله می‌رود و قابل بازگشت است.' : 'برای همیشه حذف می‌شود.', 'body' => ['move_to?' => 'integer?|موارد وابسته به این شناسه منتقل شوند'], 'errors' => $denied + [409 => 'چیزهایی به این مورد وصل است (has_dependents)؛ مقصدهای مجاز در move_to است']]);
            if ($r::trashable()) {
                $s->on('post', $path.'/{id}/restore', ['tag' => $tag, 'summary' => 'بازگرداندن از سطل زباله', 'returns' => ['data' => "#{$name}"], 'errors' => $denied]);
            }
        }
        $actions = $r->actions();
        if ($actions !== []) {
            $list = implode("\n", array_map(fn (Action $a): string => '- `'.$a->key.'` '.$a->label.($a->getFields() !== [] ? ' (ورودی: '.implode('، ', array_map(fn (Field $f): string => '`'.$f->name.'` '.$f->label, $a->getFields())).')' : ''), $actions));
            $s->on('post', $path.'/{id}/actions/{action}', ['tag' => $tag, 'summary' => 'اجرای عملیات', 'description' => $list, 'actions' => array_map(fn (Action $a): string => $a->key, $actions), 'body' => 'object', 'returns' => ['message' => 'string', 'result' => 'object?', 'data' => "#{$name}?"], 'errors' => $denied]);
        }
    }

    private static function webhooks(Spec $s): void
    {
        $user = ['id' => 'uuid', 'customer' => 'string?|شناسه مشتری در سایت شما', 'telegram_id' => 'integer?', 'username' => 'string?', 'name' => 'string'];
        $data = [
            'order' => ['bot_id' => 'integer', 'order' => ['id' => 'integer', 'code' => 'string', 'type' => 'string', 'status' => 'string', 'total' => 'integer', 'discount' => 'integer', 'product_id' => 'integer?', 'service_id' => 'integer?', 'ref' => 'string?|شماره سفارش سایت شما'], 'user' => $user],
            'payment' => ['bot_id' => 'integer', 'payment' => ['id' => 'uuid', 'gateway' => 'string', 'amount' => 'integer', 'status' => 'string', 'reference' => 'string?', 'order_id' => 'integer?'], 'user' => $user],
            'service' => ['bot_id' => 'integer', 'service' => ['id' => 'integer', 'uuid' => 'uuid', 'name' => 'string', 'status' => 'string', 'volume_bytes' => 'integer', 'used_bytes' => 'integer', 'expires_at' => 'datetime?'], 'user' => $user], 'user' => ['bot_id' => 'integer', 'user' => $user],
        ];
        foreach (WebhookDispatcher::EVENTS as $event => $label) {
            $s->webhook($event, $label, ['id' => 'uuid|برای شناختن پیام تکراری', 'event' => 'string', 'created_at' => 'datetime', 'data' => $data[explode('.', $event)[0]]]);
        }
    }

    /**
     * @param  array<string,array<string,mixed>>  $properties
     * @param  list<string>  $required
     * @return array<string,mixed>
     */
    private static function properties(array $properties, string $description = '', array $required = []): array
    {
        return array_filter(['type' => 'object', 'description' => $description, 'properties' => $properties, 'required' => $required], fn ($v): bool => $v !== '' && $v !== []);
    }

    /** @return array<string,array<string,mixed>> */
    private static function fields(Resource $r, bool $create): array
    {
        $out = [];
        // ویرایش گاهی فیلدهای کمتری دارد (مثلاً کاربر نماینده بعد از ساخت عوض نمی‌شود)
        foreach ($create ? $r->fields(null) : $r->documentedFields() as $field) {
            $out[$field->name] = self::field($field);
        }

        return $out;
    }

    /** @return array<string,mixed> */
    private static function field(Field $f): array
    {
        $schema = match ($f->type) {
            'number', 'money', 'relation', 'user' => ['type' => ['integer', 'null']], 'decimal', 'gb' => ['type' => ['number', 'null']], 'toggle' => ['type' => 'boolean'], 'date' => ['type' => ['string', 'null'], 'format' => 'date-time'],
            'multi', 'tags' => ['type' => 'array', 'items' => []], 'servers' => ['type' => 'array', 'items' => Spec::shape(['id' => 'integer', 'inbounds' => ['any']])],
            'repeater' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => array_merge(...array_map(fn (Field $c): array => [$c->name => self::field($c)], $f->children()))]],
            'select' => $f->staticOptions() !== [] ? ['type' => ['string', 'null'], 'enum' => [...$f->staticOptions(), null]] : ['type' => ['string', 'integer', 'null']], default => ['type' => ['string', 'null']],
        };

        return [...$schema, 'description' => $f->note()];
    }

    /** @return array<string,mixed> */
    private static function column(Column $c): array
    {
        return [...match ($c->type) {
            'money', 'bytes' => ['type' => ['integer', 'null']], 'number', 'progress' => ['type' => ['number', 'integer', 'null']], 'date' => ['type' => ['string', 'null'], 'format' => 'date-time'], 'badge' => ['type' => ['string', 'integer', 'boolean', 'null']], default => ['type' => ['string', 'integer', 'null']],
        }, 'description' => $c->label];
    }
}
