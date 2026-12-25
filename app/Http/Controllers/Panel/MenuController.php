<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Models\BotButton;
use App\Panel\Field;
use App\Panel\ResourceManager;
use App\Telegram\Pipeline\MenuService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** منوساز با کشیدن و رها کردن و پیش‌نمایش زنده تلگرام. */
final class MenuController extends Controller
{
    public function __construct(private readonly ResourceManager $manager) {}

    public function show(Request $request): Response
    {
        $this->need('content.view');
        $bots = $this->bots();
        $limited = ! empty($this->admin()->bot_ids);
        $bot = $request->integer('bot') ?: ($limited ? array_key_first($bots) : null);
        $bot !== null && $this->needBot($bot);
        $own = BotButton::query()->where('bot_id', $bot)->orderBy('row')->orderBy('sort')->orderBy('id')->get();
        // ربات بدون منوی اختصاصی، منوی مشترک را نشان می‌دهد
        $inherited = $bot !== null && $own->isEmpty();
        $buttons = $inherited ? BotButton::query()->whereNull('bot_id')->orderBy('row')->orderBy('sort')->orderBy('id')->get() : $own;
        $resource = $this->manager->open('buttons', $this->admin());

        return Inertia::render('Menu/Builder', [
            'bots' => $bots, 'bot' => $bot, 'limited' => $limited, 'inherited' => $inherited,
            'buttons' => $buttons->map(fn (BotButton $b): array => ['id' => $b->id, 'parent' => $b->parent_id, 'keyboard' => $b->keyboard, 'text' => $b->text, 'emoji' => $b->emoji, 'caption' => $b->caption(), 'style' => $b->style, 'action' => $b->action, 'row' => $b->row, 'sort' => $b->sort, 'active' => $b->is_active, 'system' => $b->is_system, 'conditions' => array_filter($b->conditions ?? []) !== [], 'values' => $this->manager->values($resource, $b)])->all(),
            'fields' => array_map(fn (Field $f): array => $f->toArray(), $resource->fields(null)), 'defaults' => $this->manager->values($resource, null),
            'actions' => BotButton::ACTIONS, 'brand' => (string) setting('general.brand', '', $bot), 'text' => bt('start.menu', ['name' => 'سارا', 'brand' => (string) setting('general.brand', '', $bot), 'balance' => '۱۲۰٬۰۰۰ تومان', 'services' => '۲']),
            'can_edit' => $this->admin()->allowed('content.edit'),
        ]);
    }

    /** ذخیره چیدمان: هر ردیف فهرستی از شناسه‌هاست. */
    public function arrange(Request $request): RedirectResponse
    {
        $this->need('content.edit');
        $data = $request->validate(['rows' => ['required', 'array', 'max:60'], 'rows.*' => ['array', 'max:8'], 'rows.*.*' => ['integer']]);
        $resource = $this->manager->open('buttons', $this->admin(), 'edit');
        $allowed = $this->manager->query($resource)->whereKey(array_merge(...array_values($data['rows'])))->pluck('id')->flip();
        DB::transaction(function () use ($data, $allowed): void {
            foreach (array_values(array_filter($data['rows'])) as $row => $ids) {
                foreach (array_values($ids) as $sort => $id) {
                    isset($allowed[$id]) && BotButton::query()->whereKey($id)->toBase()->update(['row' => $row, 'sort' => $sort, 'updated_at' => now()]);
                }
            }
        });
        MenuService::flush();

        return back();
    }

    /** کپی منوی مشترک برای یک ربات تا جداگانه ویرایش شود. */
    public function customize(Request $request): RedirectResponse
    {
        $this->need('content.edit');
        $bot = (int) $request->validate(['bot' => ['required', 'integer', 'exists:bots,id']])['bot'];
        $this->needBot($bot);
        if (BotButton::query()->where('bot_id', $bot)->doesntExist()) {
            DB::transaction(function () use ($bot): void {
                $map = [];
                foreach (BotButton::query()->whereNull('bot_id')->orderByRaw('parent_id is not null')->orderBy('id')->get() as $button) {
                    $copy = $button->replicate();
                    $copy->setAttribute('bot_id', $bot);
                    $copy->parent_id = $button->parent_id !== null ? ($map[$button->parent_id] ?? null) : null;
                    $copy->save();
                    $map[$button->id] = $copy->id;
                }
            });
            MenuService::flush();
        }

        return redirect()->route('panel.menu', ['bot' => $bot])->with('message', 'منوی این ربات جدا شد. تغییرها فقط روی همین ربات اثر دارد.');
    }

    public function reset(Request $request): RedirectResponse
    {
        $this->need('content.delete');
        $bot = (int) $request->validate(['bot' => ['required', 'integer', 'exists:bots,id']])['bot'];
        $this->needBot($bot);
        BotButton::query()->where('bot_id', $bot)->delete();
        MenuService::flush();

        return redirect()->route('panel.menu', ['bot' => $bot])->with('message', 'این ربات دوباره از منوی مشترک استفاده می‌کند.');
    }
}
