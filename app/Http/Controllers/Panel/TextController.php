<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Exceptions\ShopException;
use App\Models\BotText as TextModel;
use App\Services\ActivityLogger;
use App\Telegram\Support\BotText;
use App\Telegram\Support\TelegramHtml;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** ویرایش متن‌های ربات بدون دست زدن به کد، با متغیر و پیش‌نمایش. */
final class TextController extends Controller
{
    private const GROUPS = [
        'start' => 'شروع و منوی اصلی', 'shop' => 'فروشگاه', 'order' => 'سفارش و فاکتور', 'payment' => 'پرداخت', 'delivery' => 'تحویل سرویس', 'service' => 'مدیریت سرویس', 'notice' => 'یادآوری‌ها', 'wallet' => 'کیف پول', 'referral' => 'دعوت از دوستان', 'campaign' => 'جایزه‌ها',
        'ticket' => 'پشتیبانی', 'profile' => 'حساب کاربر', 'help' => 'آموزش و سؤال‌ها', 'reseller' => 'نمایندگی', 'gate' => 'ورود و عضویت', 'common' => 'دکمه‌های عمومی', 'units' => 'واحدها', 'admin' => 'مدیریت داخل ربات',
    ];

    public function __construct(private readonly BotText $texts) {}

    public function show(Request $request): Response
    {
        $this->need('content.view');
        $bot = $this->scope($request);
        $locale = 'fa';
        $defaults = $this->texts->defaults($locale);
        $own = TextModel::query()->where(['bot_id' => $bot, 'locale' => $locale])->pluck('value', 'key')->all();
        $shared = $bot > 0 ? TextModel::query()->where(['bot_id' => 0, 'locale' => $locale])->pluck('value', 'key')->all() : [];
        $rows = [];
        foreach ($defaults as $key => $default) {
            $base = $shared[$key] ?? $default;
            preg_match_all('/\{([a-z_]+)\}/', $default, $m);
            $rows[] = ['key' => $key, 'group' => explode('.', $key)[0], 'value' => $own[$key] ?? $base, 'default' => $base, 'changed' => isset($own[$key]), 'vars' => array_values(array_unique($m[1])), 'long' => str_contains($default, "\n") || mb_strlen($default) > 60];
        }

        return Inertia::render('Texts/Index', ['rows' => $rows, 'groups' => array_filter(self::GROUPS, fn (string $g): bool => collect($rows)->contains('group', $g), ARRAY_FILTER_USE_KEY), 'bots' => $this->bots(), 'bot' => $bot ?: null, 'limited' => ! empty($this->admin()->bot_ids), 'can_edit' => $this->admin()->allowed('content.edit')]);
    }

    public function save(Request $request, ActivityLogger $activity): RedirectResponse
    {
        $this->need('content.edit');
        $bot = $this->scope($request);
        $data = $request->validate(['key' => ['required', 'string', 'max:120'], 'value' => ['nullable', 'string', 'max:3500']], [], ['value' => 'متن']);
        $default = $this->texts->defaults('fa')[$data['key']] ?? throw new ShopException('این متن وجود ندارد.');
        $value = trim((string) ($data['value'] ?? ''));
        $before = TextModel::query()->where(['bot_id' => $bot, 'locale' => 'fa', 'key' => $data['key']])->value('value');
        if ($value === '' || ($value === $default && $bot === 0)) {
            TextModel::query()->where(['bot_id' => $bot, 'locale' => 'fa', 'key' => $data['key']])->delete();
        } else {
            // HTML خراب باعث می‌شود تلگرام کل پیام را رد کند، پس همین‌جا گرفته می‌شود
            if (($error = TelegramHtml::error($value)) !== null) {
                throw ValidationException::withMessages(['value' => $error]);
            }
            TextModel::query()->updateOrCreate(['bot_id' => $bot, 'locale' => 'fa', 'key' => $data['key']], ['value' => $value]);
        }
        $this->texts->flush($bot, 'fa');
        $activity->write('text_changed', null, [$data['key'] => $before ?? $default], [$data['key'] => $value !== '' ? $value : $default]);

        return back()->with('message', $value === '' ? 'متن به حالت اولیه برگشت.' : 'متن ذخیره شد و همین حالا در ربات دیده می‌شود.');
    }

    private function scope(Request $request): int
    {
        $bot = $request->integer('bot');
        if ($bot === 0 && ! empty($this->admin()->bot_ids)) {
            $bot = (int) array_key_first($this->bots());
        }
        $bot > 0 && $this->needBot($bot);
        if ($bot === 0 && ! empty($this->admin()->bot_ids)) {
            abort(403);
        }

        return $bot;
    }
}
