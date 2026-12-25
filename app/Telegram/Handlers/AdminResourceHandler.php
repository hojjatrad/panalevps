<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Exceptions\ShopException;
use App\Models\Admin;
use App\Models\Inbound;
use App\Models\Order;
use App\Models\Server;
use App\Models\User;
use App\Panel\Action;
use App\Panel\Column;
use App\Panel\DependencyException;
use App\Panel\Field;
use App\Panel\Resource;
use App\Panel\ResourceManager;
use App\Panel\ResourceRegistry;
use App\Services\Orders\InvoicePdf;
use App\Telegram\Api\InputFile;
use App\Telegram\Ctx;
use App\Telegram\Support\Btn;
use App\Telegram\Support\Screen;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** مدیریت همه موجودیت‌ها از داخل ربات با همان تعریف‌های پنل وب: دیدن، ساختن، ویرایش، خاموش و روشن، حذف و عملیات ویژه. */
final class AdminResourceHandler
{
    private const PER_PAGE = 8;

    /** بخش‌هایی که در منوی ربات دیده می‌شوند، به ترتیب استفاده روزمره. */
    private const MENU = ['products' => '📦', 'categories' => '🗂', 'brands' => '🏷', 'services' => '📡', 'orders' => '🛒', 'payments' => '💳', 'servers' => '🖥', 'locations' => '🌍', 'coupons' => '🎟', 'gift-cards' => '🎁', 'payment-methods' => '🏦', 'bank-cards' => '💳', 'crypto-wallets' => '🪙', 'stock' => '🗄', 'resellers' => '🤝', 'reseller-tiers' => '🥇', 'reseller-requests' => '🙋', 'campaigns' => '🎡', 'broadcasts' => '📣', 'tracking-links' => '🔗', 'buttons' => '⌨️', 'channels' => '📢', 'tutorials' => '🎓', 'faqs' => '❓', 'departments' => '🗃', 'canned-replies' => '💬', 'users' => '👥', 'app-accounts' => '📱', 'notices' => '🔔', 'product-prices' => '🏷', 'transactions' => '💱', 'reseller-invoices' => '🧾'];

    public function __construct(private readonly ResourceManager $manager, private readonly ResourceRegistry $registry) {}

    public function menu(Ctx $ctx): void
    {
        $visible = $this->registry->visibleTo($this->admin($ctx));
        $buttons = [];
        foreach (self::MENU as $key => $emoji) {
            if (isset($visible[$key]) && $visible[$key]::inBot()) {
                $buttons[] = Btn::cb($emoji.' '.$visible[$key]::plural(), 'a.r:'.$key);
            }
        }
        foreach (array_diff_key($visible, self::MENU) as $key => $class) {
            $class::inBot() && $buttons[] = Btn::cb('▫️ '.$class::plural(), 'a.r:'.$key);
        }
        $ctx->show(Screen::make(bt('admin.manage_text'))->grid($buttons)->back('a'));
    }

    /** a.r:بخش:صفحه */
    public function list(Ctx $ctx): void
    {
        $this->guard($ctx, function () use ($ctx): void {
            $r = $this->open($ctx);
            $page = max(1, $ctx->arg(1, 1));
            $search = (string) ($ctx->previous['name'] ?? '') === 'admin_list' ? (string) ($ctx->previous['data']['search'] ?? '') : (string) $ctx->stateData('search', '');
            $rows = $this->manager->list($r, ['page' => $page, 'search' => $search], self::PER_PAGE);
            $screen = Screen::make('<b>'.$r::plural().'</b> ('.Fa::number($rows->total()).')'.($search !== '' ? "\n🔎 ".e($search) : ($r::help() !== '' ? "\n".$r::help() : '')).($rows->isEmpty() ? "\n\n".bt('admin.empty') : ''));
            foreach ($rows as $record) {
                $flag = $r::toggleable() ? ($record->getAttribute('is_active') ? '🟢 ' : '⚪️ ') : '';
                $extra = collect($r->columns())->skip(1)->first(fn (Column $c): bool => in_array($c->type, ['money', 'badge', 'progress'], true));
                $screen->row(Btn::cb(Str::limit($flag.$r->title($record).($extra !== null ? ' • '.$extra->cell($record)['t'] : ''), 60), 'a.rv:'.$r::key().':'.$record->getKey()));
            }
            $screen->row($page > 1 ? Btn::cb(bt('common.newer'), 'a.r:'.$r::key().':'.($page - 1)) : null, $rows->hasMorePages() ? Btn::cb(bt('common.older'), 'a.r:'.$r::key().':'.($page + 1)) : null)
                ->row(Btn::cb(bt('admin.search'), 'a.rq:'.$r::key()), $r::creatable() && $ctx->adminCan($r::permission().'.edit') ? Btn::cb(bt('admin.create', ['label' => $r::label()]), 'a.rn:'.$r::key(), 'success') : null)->back('a.m');
            if ($search !== '') {
                $ctx->ask('admin_list', ['key' => $r::key(), 'search' => $search]); // صفحه بعد هم با همین جستجو
            }
            $ctx->show($screen);
        });
    }

    public function askSearch(Ctx $ctx): void
    {
        $r = $this->open($ctx);
        $ctx->ask('admin_list', ['key' => $r::key(), 'search' => '']);
        $ctx->show(Screen::make(bt('admin.ask_search', ['label' => $r::plural()]))->back('a.r:'.$r::key()));
    }

    public function searchTyped(Ctx $ctx): void
    {
        $key = (string) $ctx->stateData('key');
        $ctx->ask('admin_list', ['key' => $key, 'search' => $ctx->text()]);
        $ctx->args = [$key];
        $this->list($ctx);
    }

    /** a.rv:بخش:شناسه */
    public function view(Ctx $ctx, ?string $notice = null): void
    {
        $this->guard($ctx, function () use ($ctx, $notice): void {
            $r = $this->open($ctx);
            $record = $this->manager->find($r, $ctx->arg(1));
            $key = $r::key();
            $id = $record->getKey();
            $lines = [];
            foreach ($r->columns() as $column) {
                $text = $column->cell($record)['t'];
                $lines[] = '• '.$column->label.': '.($column->type === 'code' ? '<code>'.e($text).'</code>' : '<b>'.e($text).'</b>');
            }
            $screen = Screen::make(($notice !== null ? $notice."\n\n" : '').'<b>'.e($r->title($record))."</b>\n\n".implode("\n", $lines));
            $edit = $ctx->adminCan($r::permission().'.edit');
            $screen->row($edit && $r::toggleable() ? Btn::cb(bt($record->getAttribute('is_active') ? 'common.turn_off' : 'common.turn_on'), "a.rt:{$key}:{$id}", $record->getAttribute('is_active') ? null : 'success') : null, $edit && $r::editable() && $r->fields($record) !== [] ? Btn::cb(bt('admin.edit'), "a.re:{$key}:{$id}") : null);
            $actions = [];
            foreach ($r->actions() as $action) {
                if ($action->isRow() && $action->isVisible($record) && $ctx->adminCan($action->permissionFor($r::permission()))) {
                    $actions[] = Btn::cb($action->label, "a.ra:{$key}:{$id}:{$action->key}", in_array($action->getStyle(), ['success', 'danger', 'primary'], true) ? $action->getStyle() : null);
                }
            }
            $screen->grid($actions)->row($edit && $r::duplicable() ? Btn::cb(bt('admin.duplicate'), "a.rc:{$key}:{$id}") : null, $r::deletable() && $ctx->adminCan($r::permission().'.delete') ? Btn::cb(bt('admin.delete'), "a.rd:{$key}:{$id}", 'danger') : null);
            $ctx->show($screen->back('a.r:'.$key));
        });
    }

    public function toggle(Ctx $ctx): void
    {
        $this->guard($ctx, function () use ($ctx): void {
            $r = $this->open($ctx);
            $record = $this->manager->toggle($r, $ctx->arg(1));
            $ctx->toast(bt($record->getAttribute('is_active') ? 'admin.turned_on' : 'admin.turned_off'));
            $this->view($ctx);
        });
    }

    public function duplicate(Ctx $ctx): void
    {
        $this->guard($ctx, function () use ($ctx): void {
            $copy = $this->manager->duplicate($this->open($ctx), $ctx->arg(1));
            $ctx->args = [$ctx->args[0] ?? '', (string) $copy->getKey(), ...array_slice($ctx->args, 2)];
            $this->view($ctx, bt('admin.duplicated'));
        });
    }

    public function askDelete(Ctx $ctx): void
    {
        $this->guard($ctx, function () use ($ctx): void {
            $r = $this->open($ctx);
            $record = $this->manager->find($r, $ctx->arg(1));
            $base = $r::key().':'.$record->getKey();
            $ctx->show(Screen::make(bt('admin.ask_delete', ['name' => $r->title($record)]))->row(Btn::cb(bt('admin.delete_yes'), 'a.rx:'.$base, 'danger'), Btn::cb(bt('common.cancel'), 'a.rv:'.$base)));
        });
    }

    public function delete(Ctx $ctx): void
    {
        $this->guard($ctx, function () use ($ctx): void {
            $r = $this->open($ctx);
            $id = $ctx->arg(1);
            try {
                $this->manager->trash($r, $id, $ctx->arg(2) ?: null);
            } catch (DependencyException $e) {
                // به‌جای حذف، انتقال یا خاموش کردن پیشنهاد می‌شود
                $screen = Screen::make('⚠️ '.e($e->getMessage())."\n\n".bt($e->targets !== [] ? 'admin.move_or_disable' : 'admin.disable_instead'));
                foreach (array_slice($e->targets, 0, 12, true) as $target => $name) {
                    $screen->row(Btn::cb(bt('admin.move_to', ['name' => (string) $name]), "a.rx:{$r::key()}:{$id}:{$target}"));
                }
                $ctx->show($screen->row($r::toggleable() ? Btn::cb(bt('common.turn_off'), "a.rt:{$r::key()}:{$id}") : null)->back("a.rv:{$r::key()}:{$id}"));

                return;
            }
            $ctx->toast(bt('admin.deleted'));
            $ctx->args = [$r::key()];
            $this->list($ctx);
        });
    }

    // ---------- ویرایش تک‌فیلدی

    public function fields(Ctx $ctx): void
    {
        $this->guard($ctx, function () use ($ctx): void {
            $r = $this->open($ctx);
            $record = $this->manager->find($r, $ctx->arg(1));
            $values = $this->manager->values($r, $record);
            $buttons = [];
            foreach ($r->fields($record) as $i => $field) {
                if (($field->type === 'servers' || $this->supported($field)) && $this->shown($field, $values)) {
                    $buttons[] = Btn::cb(Str::limit($field->label.': '.$this->present($field, $values[$field->name] ?? null), 58), "a.rf:{$r::key()}:{$record->getKey()}:{$i}");
                }
            }
            $ctx->show(Screen::make(bt('admin.edit_text', ['name' => $r->title($record)]))->grid($buttons, 1)->back("a.rv:{$r::key()}:{$record->getKey()}"));
        });
    }

    /** a.rf:بخش:شناسه:شماره‌فیلد */
    public function editField(Ctx $ctx): void
    {
        $this->guard($ctx, function () use ($ctx): void {
            $r = $this->open($ctx);
            $record = $this->manager->find($r, $ctx->arg(1));
            $field = $r->fields($record)[$ctx->arg(2)] ?? throw new ShopException(bt('common.expired_button'));
            if ($field->type === 'toggle') {
                $this->store($ctx, $r, $record, $field, ! data_get($record, $field->name));

                return;
            }
            if ($field->type === 'servers') {
                $this->servers($ctx, $r, $record, $ctx->arg(2));

                return;
            }
            $ctx->ask('admin_field', ['key' => $r::key(), 'id' => $record->getKey(), 'field' => $field->name]);
            $current = $this->present($field, $this->manager->values($r, $record)[$field->name] ?? null);
            $ctx->show($this->question($field, bt('admin.current', ['value' => $current]), fn (int $n): string => "a.rs:{$r::key()}:{$record->getKey()}:{$ctx->arg(2)}:{$n}", ! $field->isRequired())->back("a.re:{$r::key()}:{$record->getKey()}"));
        });
    }

    /** a.rs:بخش:شناسه:فیلد:گزینه (-1 یعنی خالی) */
    public function pickOption(Ctx $ctx): void
    {
        $this->guard($ctx, function () use ($ctx): void {
            $r = $this->open($ctx);
            $record = $this->manager->find($r, $ctx->arg(1));
            $field = $r->fields($record)[$ctx->arg(2)] ?? throw new ShopException(bt('common.expired_button'));
            if ($field->type === 'servers') {
                $this->toggleServer($ctx, $r, $record, $field);

                return;
            }
            $this->store($ctx, $r, $record, $field, $ctx->arg(3) < 0 ? null : (array_keys($field->resolveOptions())[$ctx->arg(3)] ?? null));
        });
    }

    public function fieldTyped(Ctx $ctx): void
    {
        $this->guard($ctx, function () use ($ctx): void {
            $ctx->args = [(string) $ctx->stateData('key'), (string) $ctx->stateData('id')];
            $r = $this->open($ctx);
            $record = $this->manager->find($r, $ctx->arg(1));
            $field = collect($r->fields($record))->first(fn (Field $f): bool => $f->name === $ctx->stateData('field')) ?? throw new ShopException(bt('common.expired_button'));
            $this->store($ctx, $r, $record, $field, $this->read($ctx, $field));
        });
    }

    /** اتصال محصول به سرورها: هر لمس یک سرور را وصل یا جدا می‌کند و همان صفحه می‌ماند. */
    private function servers(Ctx $ctx, Resource $r, Model $record, int $index, ?string $notice = null): void
    {
        $linked = array_column((array) $this->manager->values($r, $record)['servers'], 'id');
        $base = $r::key().':'.$record->getKey();
        $rows = Server::query()->with('location')->withCount(['inbounds' => fn ($q) => $q->whereNull('missing_at')])->orderBy('sort')->orderBy('id')->limit(45)->get();
        $screen = Screen::make(($notice !== null ? $notice."\n\n" : '').bt($rows->isEmpty() ? 'admin.no_servers' : 'admin.pick_servers', ['name' => $r->title($record), 'count' => Fa::digits(count($linked))]));
        foreach ($rows as $s) {
            $on = in_array($s->id, $linked, true);
            $screen->row(Btn::cb(($on ? '✅ ' : '▫️ ').Str::limit($s->name.($s->location !== null ? ' • '.$s->location->name : ''), 40), "a.rs:{$base}:{$index}:{$s->id}"), ...($on && (int) $s->getAttribute('inbounds_count') > 1 ? [Btn::cb('⚙️ اینباندها', "a.ri:{$base}:{$index}:{$s->id}")] : []));
        }
        $ctx->show($screen->back('a.rv:'.$base));
    }

    /** a.ri:بخش:شناسه:فیلد:سرور[:ردیف اینباند] — اینباندهایی که این محصول روی آن سرور استفاده می‌کند؛ بدون انتخاب یعنی همه */
    public function inbounds(Ctx $ctx): void
    {
        $this->guard($ctx, function () use ($ctx): void {
            $r = $this->open($ctx);
            $record = $this->manager->find($r, $ctx->arg(1));
            $field = $r->fields($record)[$ctx->arg(2)] ?? throw new ShopException(bt('common.expired_button'));
            $server = Server::query()->whereKey($ctx->arg(3))->first() ?? throw new ShopException(bt('common.expired_button'));
            $links = (array) $this->manager->values($r, $record)['servers'];
            $at = array_search($server->id, array_map('intval', array_column($links, 'id')), true);
            if ($field->type !== 'servers' || $at === false) {
                throw new ShopException(bt('common.expired_button'));
            }
            $rows = $server->inbounds()->whereNull('missing_at')->orderBy('sort')->orderBy('id')->limit(60)->get();
            $chosen = array_map('strval', (array) ($links[$at]['inbounds'] ?? []));
            if (($tapped = $rows->firstWhere('id', $ctx->arg(4))) !== null) {
                $chosen = in_array($tapped->remote_id, $chosen, true) ? array_diff($chosen, [$tapped->remote_id]) : [...$chosen, $tapped->remote_id];
                $types = array_column((array) ($server->structure['inbounds'] ?? []), 'id', 'id');
                $links[$at]['inbounds'] = array_values(array_map(fn (string $id): int|string => $types[$id] ?? $id, $chosen));
                $this->manager->save($r, (int) $record->getKey(), [$field->name => $links], [$field->name]);
            }
            $base = $r::key().':'.$record->getKey().':'.$ctx->arg(2);
            $buttons = $rows->map(fn (Inbound $i): array => Btn::cb((in_array($i->remote_id, $chosen, true) ? '✅ ' : '▫️ ').Str::limit($i->name, 36).($i->sells() ? '' : ' (خاموش)'), "a.ri:{$base}:{$server->id}:{$i->id}"));
            $ctx->show(Screen::make(bt('admin.pick_inbounds', ['name' => $r->title($record), 'server' => $server->name]))->grid($buttons, 1)->back("a.rf:{$base}"));
        });
    }

    private function toggleServer(Ctx $ctx, Resource $r, Model $record, Field $field): void
    {
        $linked = (array) $this->manager->values($r, $record)['servers'];
        $id = $ctx->arg(3);
        $kept = array_values(array_filter($linked, fn (array $row): bool => (int) $row['id'] !== $id));
        $added = count($kept) === count($linked);
        $this->manager->save($r, (int) $record->getKey(), [$field->name => $added ? [...$linked, ['id' => $id, 'inbounds' => []]] : $kept], [$field->name]);
        $ctx->toast(bt($added ? 'admin.server_linked' : 'admin.server_unlinked'));
        $this->servers($ctx, $r, $record, $ctx->arg(2));
    }

    private function store(Ctx $ctx, Resource $r, Model $record, Field $field, mixed $value): void
    {
        // فیلدهای شرطی به مقدار فعلی فیلدهای دیگر نگاه می‌کنند
        $this->manager->save($r, (int) $record->getKey(), [...$this->manager->values($r, $record), $field->name => $value], [$field->name]);
        $ctx->clearState();
        $ctx->args = [$r::key(), (string) $record->getKey()];
        $this->view($ctx, bt('common.saved'));
    }

    // ---------- ساخت و عملیات، سؤال به سؤال

    public function create(Ctx $ctx): void
    {
        $this->guard($ctx, function () use ($ctx): void {
            $r = $this->open($ctx);
            if (! $r::creatable()) {
                throw new ShopException(bt('admin.web_only'));
            }
            $defaults = array_filter($this->manager->values($r, null), fn ($v): bool => $v !== null);
            if (($ctx->admin()->bot_ids ?? []) !== [] && $r::scoped()) {
                $defaults['bot_id'] = $ctx->bot->id;
            }
            $this->next($ctx, ['mode' => 'create', 'key' => $r::key(), 'data' => $defaults, 'step' => -1]);
        });
    }

    /** a.ra:بخش:شناسه:عملیات */
    public function action(Ctx $ctx): void
    {
        $this->guard($ctx, function () use ($ctx): void {
            $r = $this->open($ctx);
            $action = $this->findAction($r, (string) ($ctx->args[2] ?? ''));
            if (! $ctx->adminCan($action->permissionFor($r::permission()))) {
                throw new ShopException(bt('admin.not_allowed'));
            }
            $form = ['mode' => 'action', 'key' => $r::key(), 'id' => $ctx->arg(1), 'action' => $action->key, 'data' => [], 'step' => -1];
            foreach ($action->getFields() as $field) {
                $field->getDefault() !== null && $form['data'][$field->name] = $field->getDefault();
            }
            if ($action->getFields() === [] && $action->getConfirm() === null) {
                $this->finish($ctx, $form);

                return;
            }
            $this->next($ctx, $form);
        });
    }

    /** گزینه انتخاب‌شده در فرم: a.fo:شماره‌گزینه، a.fs یعنی رد کردن و a.fy یعنی تأیید نهایی */
    public function formOption(Ctx $ctx): void
    {
        $this->guard($ctx, function () use ($ctx): void {
            $form = $this->form($ctx->previous);
            $field = $this->formFields($ctx, $form)[$form['step']] ?? throw new ShopException(bt('common.expired_button'));
            $form['data'][$field->name] = $field->type === 'toggle' ? $ctx->arg(0) === 1 : (array_keys($field->resolveOptions())[$ctx->arg(0)] ?? null);
            $this->check($field, $form['data']);
            $this->next($ctx, $form);
        });
    }

    public function formSkip(Ctx $ctx): void
    {
        $this->guard($ctx, fn () => $this->next($ctx, $this->form($ctx->previous)));
    }

    public function formSubmit(Ctx $ctx): void
    {
        $this->guard($ctx, fn () => $this->finish($ctx, $this->form($ctx->previous)));
    }

    public function formTyped(Ctx $ctx): void
    {
        $this->guard($ctx, function () use ($ctx): void {
            $form = $this->form($ctx->user->state);
            $field = $this->formFields($ctx, $form)[$form['step']] ?? null;
            if ($field === null) {
                return;
            }
            $form['data'][$field->name] = $field->clean($this->read($ctx, $field));
            $this->check($field, $form['data']);
            $this->next($ctx, $form);
        });
    }

    /** @param array<string,mixed> $form */
    private function next(Ctx $ctx, array $form): void
    {
        $fields = $this->formFields($ctx, $form);
        for ($step = $form['step'] + 1; $step < count($fields); $step++) {
            $field = $fields[$step];
            // در ساخت فقط فیلدهای لازم پرسیده می‌شود؛ بقیه مقدار پیش‌فرض می‌گیرند و بعداً قابل ویرایش‌اند
            if ($this->supported($field) && $this->shown($field, $form['data']) && ($form['mode'] === 'action' || $field->isRequired() || in_array($field->name, ['price', 'volume_bytes', 'days', 'brand_id', 'credit_limit', 'location_id'], true))) {
                $form['step'] = $step;
                $ctx->ask('admin_form', $form);
                $default = $form['data'][$field->name] ?? null;
                $hint = $default !== null && $default !== '' ? bt('admin.default', ['value' => $this->present($field, $default)]) : '';
                $screen = $this->question($field, $hint, fn (int $n): string => 'a.fo:'.$n, false);
                $ctx->show($screen->row(! $field->isRequired() || $hint !== '' ? Btn::cb(bt('admin.skip'), 'a.fs') : null, Btn::cb(bt('common.cancel'), 'a', 'danger')));

                return;
            }
        }
        $action = $form['mode'] === 'action' ? $this->findAction($this->manager->open($form['key'], $this->admin($ctx)), $form['action']) : null;
        $form['step'] = count($fields);
        $ctx->ask('admin_form', $form);
        $summary = collect($fields)->filter(fn (Field $f): bool => array_key_exists($f->name, $form['data']) && $this->supported($f) && $this->shown($f, $form['data']) && ($f->isRequired() || $form['mode'] === 'action'))->map(fn (Field $f): string => '• '.$f->label.': <b>'.e($this->present($f, $form['data'][$f->name])).'</b>')->implode("\n");
        $ctx->show(Screen::make(bt('admin.confirm_form')."\n\n".($action?->getConfirm() !== null ? '⚠️ '.$action->getConfirm()."\n\n" : '').$summary)->row(Btn::cb(bt('common.confirm'), 'a.fy', 'success'), Btn::cb(bt('common.cancel'), 'a', 'danger')));
    }

    /** @param array<string,mixed> $form */
    private function finish(Ctx $ctx, array $form): void
    {
        $r = $this->manager->open($form['key'], $this->admin($ctx));
        if ($form['mode'] === 'create') {
            $record = $this->manager->save($r, null, $form['data']);
            $ctx->args = [$r::key(), (string) $record->getKey()];
            $created = bt('admin.created', ['label' => $r::label()]);
            // محصول بدون سرور قابل فروش نیست؛ مرحله بعد همین‌جا باز می‌شود
            foreach ($r->fields($record) as $i => $field) {
                if ($field->type === 'servers') {
                    $this->servers($ctx, $r, $record, $i, $created);

                    return;
                }
            }
            $this->view($ctx, $created);

            return;
        }
        $result = $this->manager->action($r, $form['action'], (int) $form['id'], $form['data']);
        if (is_array($result) && isset($result['invoice'])) {
            $order = Order::query()->findOrFail((int) $result['invoice']);
            $invoice = app(InvoicePdf::class);
            $ctx->say(Screen::make(bt('order.pdf_caption', ['code' => $order->code]))->media('document', InputFile::contents($invoice->render($order), $invoice->name($order))));
        }
        $text = is_array($result) ? (string) ($result['message'] ?? '') : (string) $result;
        foreach (is_array($result) ? ($result['steps'] ?? []) : [] as $step) {
            $text .= "\n".($step['ok'] ? '✅ ' : '❌ ').$step['step'].': '.$step['message'];
        }
        $text = e($text);
        foreach (is_array($result) ? ($result['copy'] ?? []) : [] as $label => $value) {
            $text .= "\n".e((string) $label).': <code>'.e((string) $value).'</code>';
        }
        $ctx->args = [$r::key(), (string) $form['id']];
        if ($r::key() === 'users') {
            $ctx->show(Screen::make('✅ '.$text)->row(Btn::cb(bt('admin.view_user'), 'a.uv:'.$form['id']), Btn::cb(bt('admin.open'), 'a')));

            return;
        }
        $this->view($ctx, '✅ '.$text);
    }

    /**
     * @param  array<string,mixed>|null  $state
     * @return array<string,mixed>
     */
    private function form(?array $state): array
    {
        if (($state['name'] ?? '') !== 'admin_form') {
            throw new ShopException(bt('common.expired_button'));
        }

        return $state['data'];
    }

    /**
     * @param  array<string,mixed>  $form
     * @return list<Field>
     */
    private function formFields(Ctx $ctx, array $form): array
    {
        $r = $this->manager->open($form['key'], $this->admin($ctx));

        return $form['mode'] === 'create' ? $r->fields(null) : $this->findAction($r, $form['action'])->getFields();
    }

    private function findAction(Resource $r, string $key): Action
    {
        return collect($r->actions())->first(fn (Action $a): bool => $a->key === $key) ?? throw new ShopException(bt('common.expired_button'));
    }

    // ---------- ورودی و نمایش فیلد

    /** ورودی‌های چندتایی و پیچیده فقط در پنل وب ویرایش می‌شوند. */
    private function supported(Field $field): bool
    {
        return in_array($field->type, ['text', 'textarea', 'html', 'number', 'decimal', 'money', 'gb', 'toggle', 'select', 'relation', 'date', 'emoji', 'color', 'tags', 'user', 'image', 'secret'], true);
    }

    /** @param array<string,mixed> $values */
    private function shown(Field $field, array $values): bool
    {
        $condition = $field->toArray()['showIf'] ?? null;

        return $condition === null || in_array($values[$condition['field']] ?? null, $condition['values'], false);
    }

    /** @param callable(int):string $data */
    private function question(Field $field, string $hint, callable $data, bool $clearable): Screen
    {
        $meta = $field->toArray();
        $text = '<b>'.e($field->label).'</b>'.(isset($meta['suffix']) ? ' ('.e((string) $meta['suffix']).')' : '').($hint !== '' ? "\n".$hint : '').(isset($meta['help']) ? "\n\n<i>".e((string) $meta['help']).'</i>' : '');
        $screen = Screen::make($text."\n\n".bt(match ($field->type) {
            'select', 'relation' => 'admin.pick', 'toggle' => 'admin.pick', 'date' => 'admin.type_date', 'tags' => 'admin.type_tags', 'image' => 'admin.type_image', 'user' => 'admin.type_user', default => 'admin.type_value',
        }));
        if (in_array($field->type, ['select', 'relation'], true)) {
            $n = 0;
            $buttons = [];
            foreach (array_slice($field->resolveOptions(), 0, 60, true) as $label) {
                $buttons[] = Btn::cb(Str::limit((string) $label, 40), $data($n++));
            }
            $screen->grid($buttons);
        } elseif ($field->type === 'toggle') {
            $screen->row(Btn::cb(bt('common.yes'), $data(1), 'success'), Btn::cb(bt('common.no'), $data(0)));
        }

        return $screen->row($clearable && $field->type !== 'toggle' ? Btn::cb(bt('admin.clear'), $data(-1)) : null);
    }

    private function read(Ctx $ctx, Field $field): mixed
    {
        $text = $ctx->text();

        return match ($field->type) {
            'tags' => array_values(array_filter(array_map('trim', preg_split('/[,،\n]/u', $text) ?: []))),
            'date' => Jalali::parse($text) ?? throw new ShopException(bt('admin.type_date')),
            'image' => $ctx->media()['id'] ?? throw new ShopException(bt('admin.type_image')),
            'user' => $this->findUser($ctx, $text),
            'money' => Fa::parseAmount($text) ?? $text, // «۲۵۰٬۰۰۰ تومان» هم پذیرفته می‌شود
            'html' => $ctx->html(),
            'secret' => tap($text, fn () => $ctx->attempt('deleteMessage', ['chat_id' => $ctx->user->telegram_id, 'message_id' => $ctx->message()['message_id'] ?? 0])),
            default => $text,
        };
    }

    private function findUser(Ctx $ctx, string $text): int
    {
        $needle = ltrim(Fa::normalize($text), '@');
        $user = User::query()->where(fn ($q) => ctype_digit($needle) ? $q->where('telegram_id', (int) $needle)->orWhere('id', (int) $needle) : $q->where('username', $needle))->orderByRaw('bot_id = ? desc', [$ctx->bot->id])->first();

        return $user->id ?? throw new ShopException(bt('admin.no_user'));
    }

    /**
     * اعتبارسنجی همان لحظه، نه در پایان فرم.
     *
     * @param  array<string,mixed>  $data
     */
    private function check(Field $field, array $data): void
    {
        $this->manager->validate([$field], $data);
    }

    private function present(Field $field, mixed $value): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '—';
        }

        return match ($field->type) {
            'toggle' => bt($value ? 'common.yes' : 'common.no'), 'money' => Fa::money((int) $value), 'number', 'decimal', 'gb' => Fa::digits((string) $value),
            'select', 'relation' => (string) ($field->resolveOptions()[$value] ?? $value), 'date' => $value instanceof DateTimeInterface ? Jalali::format($value) : Jalali::format(CarbonImmutable::parse((string) $value)), 'secret' => Field::MASK, 'image' => '🖼',
            'servers' => Fa::digits(count((array) $value)).' سرور', 'html', 'textarea' => Str::limit(trim(strip_tags((string) $value)), 60), 'tags' => implode('، ', (array) $value), default => is_scalar($value) ? Str::limit((string) $value, 60) : '…',
        };
    }

    private function open(Ctx $ctx): Resource
    {
        $r = $this->manager->open((string) ($ctx->args[0] ?? ''), $this->admin($ctx));
        if (! $r::inBot()) {
            throw new ShopException(bt('admin.web_only'));
        }

        return $r;
    }

    private function admin(Ctx $ctx): Admin
    {
        return $ctx->admin() ?? throw new ShopException(bt('admin.not_allowed'));
    }

    /** خطاهای پنل به پیام کوتاه فارسی تبدیل می‌شوند. */
    private function guard(Ctx $ctx, callable $callback): void
    {
        try {
            $callback();
        } catch (ValidationException $e) {
            $ctx->previous !== null && $ctx->ask((string) $ctx->previous['name'], (array) $ctx->previous['data']); // فرم از همان مرحله ادامه پیدا می‌کند
            throw new ShopException((string) collect($e->errors())->flatten()->first());
        } catch (AuthorizationException $e) {
            throw new ShopException($e->getMessage() ?: bt('admin.not_allowed'));
        } catch (ModelNotFoundException) {
            throw new ShopException(bt('admin.gone'));
        }
    }
}
