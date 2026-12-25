<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Core\Hooks\Hooks;
use App\Core\Settings\Settings;
use App\Core\Settings\SettingsSchema;
use App\Panel\Field;
use App\Panel\ResourceManager;
use App\Services\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** تنظیمات سراسری یا جدا برای هر ربات. مقدار ربات بر مقدار سراسری مقدم است. */
final class SettingsController extends Controller
{
    public function __construct(private readonly SettingsSchema $schema, private readonly Settings $settings) {}

    public function show(Request $request, ?string $group = null): Response
    {
        $this->need('settings.view');
        $bot = $this->scope($request);
        $groups = $this->groups($bot);
        $group = $group !== null && isset($groups[$group]) ? $group : array_key_first($groups);
        $stored = $this->settings->stored($bot);
        $values = $own = [];
        foreach ($groups[$group]['fields'] ?? [] as $field) {
            $values[$field->name] = $field->hydrate($bot > 0 ? $this->settings->get($field->name, null, $bot) : $this->settings->global($field->name));
            $own[$field->name] = array_key_exists($field->name, $stored);
        }

        return Inertia::render('Settings/Index', [
            'groups' => array_map(fn (array $g): array => ['label' => $g['label'], 'icon' => $g['icon'], 'color' => $g['color']], $groups), 'group' => $group,
            'fields' => array_map(fn (Field $f): array => $f->toArray(), $groups[$group]['fields'] ?? []), 'values' => $values, 'own' => $own,
            'bots' => $this->bots(), 'bot' => $bot ?: null, 'limited' => ! empty($this->admin()->bot_ids), 'can_edit' => $this->admin()->allowed('settings.edit'), 'sms_url' => route('hooks.sms'),
        ]);
    }

    public function save(Request $request, string $group, ResourceManager $manager, ActivityLogger $activity, Hooks $hooks): RedirectResponse
    {
        $this->need('settings.edit');
        $bot = $this->scope($request);
        $fields = $this->groups($bot)[$group]['fields'] ?? abort(404);
        $input = (array) $request->input('values', []);
        $data = $manager->validate($fields, $input);
        $before = $after = [];
        foreach ($fields as $field) {
            if (! array_key_exists($field->name, $data)) {
                continue;
            }
            $value = $field->dehydrate($data[$field->name]);
            $old = $bot > 0 ? $this->settings->get($field->name, null, $bot) : $this->settings->global($field->name);
            if ($value === $old || ($value === null && $old === '')) {
                continue;
            }
            $this->settings->set($field->name, $value, $bot);
            $before[$field->name] = $field->type === 'secret' ? '••••' : $old;
            $after[$field->name] = $field->type === 'secret' ? '••••' : $value;
        }
        if ($after !== []) {
            $activity->write('settings_changed', null, $before, $after);
            $hooks->fire('settings.changed', $bot, array_keys($after));
        }

        return back()->with('message', $after === [] ? 'چیزی تغییر نکرده بود.' : 'تنظیمات ذخیره شد.');
    }

    /** برگشت مقدار ربات به مقدار سراسری (یا مقدار سراسری به پیش‌فرض). */
    public function reset(Request $request): RedirectResponse
    {
        $this->need('settings.edit');
        $bot = $this->scope($request);
        $key = (string) $request->input('key');
        abort_if($this->schema->field($key) === null || ($bot > 0 && ! SettingsSchema::editablePerBot($key)), 404);
        $this->settings->forget($key, $bot);

        return back()->with('message', 'به مقدار پیش‌فرض برگشت.');
    }

    /** @return array<string, array{label:string,icon:string,color:string,fields:list<Field>}> */
    private function groups(int $bot): array
    {
        $groups = $this->schema->groups();
        if ($bot > 0) {
            foreach ($groups as $key => $group) {
                $groups[$key]['fields'] = array_values(array_filter($group['fields'], fn (Field $f): bool => SettingsSchema::editablePerBot($f->name)));
            }
        }

        return array_filter($groups, fn (array $g): bool => $g['fields'] !== []);
    }

    private function scope(Request $request): int
    {
        $limited = ! empty($this->admin()->bot_ids);
        $bot = $request->integer('bot') ?: ($limited ? (int) array_key_first($this->bots()) : 0);
        $bot > 0 && $this->needBot($bot);
        // مدیر محدود هرگز به تنظیمات سراسری نمی‌رسد
        abort_if($limited && $bot === 0, 403);

        return $bot;
    }
}
