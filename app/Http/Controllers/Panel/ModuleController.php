<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Core\Modules\Manifest;
use App\Core\Modules\ModuleCatalog;
use App\Core\Modules\ModuleManager;
use App\Core\Support\Jalali;
use App\Exceptions\ShopException;
use App\Models\PaymentMethod;
use App\Models\Server;
use App\Services\ActivityLogger;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use RuntimeException;

final class ModuleController extends Controller
{
    public function __construct(private readonly ModuleManager $modules, private readonly ActivityLogger $activity) {}

    public function show(Request $request, ModuleCatalog $catalog): Response
    {
        $this->needWhole('system.view');

        return Inertia::render('Modules/Index', [
            'modules' => array_values(array_map(fn (Manifest $m): array => ['id' => $m->id, 'name' => $m->name, 'version' => $m->version, 'type' => $m->type, 'description' => $m->description, 'icon' => $m->icon, 'color' => $m->color, 'author' => $m->author, 'warning' => $m->warning, 'enabled' => $this->modules->isEnabled($m->id), 'requires' => array_keys($m->requires), 'failure' => $this->modules->failures[$m->id] ?? null, 'items' => array_map(fn (string $c): string => class_exists($c) ? $c::label() : class_basename($c), [...$m->gateways, ...$m->panels]), 'used' => $this->used($m), 'removable' => ! $this->bundled($m), 'license' => $this->license($m)], $this->modules->all())),
            'can_edit' => $this->admin()->allowed('system.edit'), 'owner' => $this->admin()->isSuper(),
            // فهرست رسمی از GitHub خوانده می‌شود؛ صفحه منتظر آن نمی‌ماند
            'catalog' => Inertia::defer(fn (): array => $catalog->list($request->boolean('fresh'))),
        ]);
    }

    /** نصب یا به‌روزرسانی از مخزن رسمی. */
    public function install(Request $request, ModuleCatalog $catalog, string $id): RedirectResponse
    {
        $this->needWhole('system.edit');
        abort_unless($this->admin()->isSuper(), 403);
        $request->validate(['current' => ['required', 'current_password:admin']], [], ['current' => 'رمز شما']);
        set_time_limit(180);
        try {
            $manifest = $catalog->install($id);
        } catch (RuntimeException|InvalidArgumentException $e) {
            throw $e instanceof ShopException ? $e : new ShopException($e->getMessage(), 0, $e);
        }
        $this->activity->write('module_installed', null, null, ['module' => $manifest->id, 'version' => $manifest->version, 'source' => 'catalog']);

        return back()->with('message', '«'.$manifest->name.'» نسخه '.$manifest->version.' نصب شد.');
    }

    public function activate(Request $request, string $id): RedirectResponse
    {
        $this->needWhole('system.edit');
        abort_unless($this->admin()->isSuper(), 403);
        $data = $request->validate(['key' => ['required', 'string', 'max:300']], [], ['key' => 'کلید لایسنس']);
        $manifest = $this->modules->find($id);
        $this->modules->licenses()->activate($manifest, $data['key']);
        $this->modules->enable($id);
        $this->activity->write('module_licensed', null, null, ['module' => $id]);

        return back()->with('message', 'لایسنس «'.$manifest->name.'» تأیید و ماژول روشن شد.');
    }

    /** @return array<string,mixed>|null */
    private function license(Manifest $m): ?array
    {
        $info = $this->modules->licenses()->describe($m);

        return $info['required'] ? [...$info, 'expires_at' => $info['expires_at'] !== null ? Jalali::format(CarbonImmutable::createFromTimestampUTC($info['expires_at'])) : null] : null;
    }

    public function toggle(Request $request, string $id): RedirectResponse
    {
        $this->needWhole('system.edit');
        $active = $request->validate(['active' => ['required', 'boolean']])['active'];
        try {
            $manifest = $this->modules->find($id);
            if (! $active && ($used = $this->used($manifest)) > 0) {
                throw new ShopException('این ماژول در حال استفاده است ('.$used.' مورد). اول سرورها یا روش‌های پرداخت آن را خاموش کنید.');
            }
            $active ? $this->modules->enable($id) : $this->modules->disable($id);
        } catch (RuntimeException $e) {
            throw new ShopException($e->getMessage(), 0, $e);
        }
        $this->activity->write($active ? 'module_enabled' : 'module_disabled', null, null, ['module' => $id]);

        return back()->with('message', '«'.$manifest->name.'» '.($active ? 'روشن شد.' : 'خاموش شد.'));
    }

    /** ماژول کد PHP اجرا می‌کند، پس نصب آن فقط با مدیر کل و پس از تأیید رمز است. */
    public function upload(Request $request): RedirectResponse
    {
        $this->needWhole('system.edit');
        abort_unless($this->admin()->isSuper(), 403);
        $request->validate(['file' => ['required', 'file', 'extensions:zip', 'max:51200'], 'current' => ['required', 'current_password:admin']], [], ['file' => 'فایل ماژول', 'current' => 'رمز شما']);
        try {
            $manifest = $this->modules->installFromZip((string) $request->file('file')?->getRealPath());
        } catch (RuntimeException|InvalidArgumentException $e) {
            throw new ShopException($e->getMessage(), 0, $e);
        }
        $this->activity->write('module_installed', null, null, ['module' => $manifest->id, 'version' => $manifest->version]);

        return back()->with('message', '«'.$manifest->name.'» نسخه '.$manifest->version.' نصب شد.');
    }

    public function remove(string $id): RedirectResponse
    {
        $this->needWhole('system.edit');
        abort_unless($this->admin()->isSuper(), 403);
        $manifest = $this->modules->find($id);
        if ($this->bundled($manifest)) {
            throw new ShopException('ماژول‌های خود سیستم حذف نمی‌شوند؛ می‌توانید خاموششان کنید.');
        }
        if ($this->used($manifest) > 0) {
            throw new ShopException('این ماژول در حال استفاده است.');
        }
        $this->modules->uninstall($id);
        $this->activity->write('module_removed', null, null, ['module' => $id]);

        return back()->with('message', 'ماژول حذف شد.');
    }

    private function used(Manifest $m): int
    {
        return ($m->panels !== [] ? Server::query()->active()->whereIn('driver', array_map(fn (string $c): string => $c::key(), $m->panels))->count() : 0) + ($m->gateways !== [] ? PaymentMethod::query()->active()->whereIn('gateway', array_map(fn (string $c): string => $c::key(), $m->gateways))->count() : 0);
    }

    private function bundled(Manifest $m): bool
    {
        return preg_match('/^(gateway|panel)-/', $m->id) === 1 && $m->author === '';
    }
}
