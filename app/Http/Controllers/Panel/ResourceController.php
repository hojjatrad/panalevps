<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Core\Support\Fa;
use App\Exceptions\ShopException;
use App\Panel\DependencyException;
use App\Panel\Exchange;
use App\Panel\Field;
use App\Panel\Resource;
use App\Panel\ResourceManager;
use App\Panel\ResourceRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** یک کنترلر برای همه موجودیت‌ها؛ فهرست، فرم و عملیات از تعریف Resource ساخته می‌شود. */
final class ResourceController extends Controller
{
    public function __construct(private readonly ResourceManager $manager) {}

    public function index(Request $request, string $key): Response
    {
        $resource = $this->open($key);
        $params = $this->params($request);
        $page = $this->manager->list($resource, $params, (int) ($request->query('per') ?? 20));

        return Inertia::render('Resource/Index', [
            'schema' => $this->manager->schema($resource),
            'rows' => array_map(fn (Model $m): array => $this->manager->row($resource, $m), $page->items()),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'pages' => $page->lastPage(), 'from' => $page->firstItem(), 'to' => $page->lastItem(), 'per' => $page->perPage()],
            'params' => $params,
            'trash' => $resource::trashable() && $this->admin()->allowed($resource::permission().'.delete') ? $this->manager->query($resource, true)->count() : 0,
        ]);
    }

    public function form(string $key, ?int $id = null): Response
    {
        $resource = $this->open($key, $id === null ? 'edit' : 'view');
        if ($id === null && ! $resource::creatable()) {
            abort(404);
        }
        $record = $id !== null ? $this->manager->find($resource, $id) : null;

        return Inertia::render('Resource/Form', [
            'schema' => $this->manager->schema($resource),
            'fields' => array_map(fn (Field $f): array => $f->toArray(), $resource->fields($record)),
            'values' => $this->manager->values($resource, $record),
            'record' => $record !== null ? ['id' => $record->getKey(), 'title' => $resource->title($record), 'url' => $resource->url($record)] : null,
        ]);
    }

    public function save(Request $request, string $key, ?int $id = null): RedirectResponse
    {
        $resource = $this->open($key, 'edit');
        $record = $this->manager->save($resource, $id, (array) $request->input('values', []));
        $message = $resource::label().($id === null ? ' ساخته شد.' : ' ذخیره شد.');
        if ($request->boolean('again')) {
            return redirect()->route('panel.resource.create', $key)->with('message', $message);
        }
        if ($request->boolean('stay')) {
            return back()->with('message', $message);
        }

        return redirect()->to($resource->url($record) ?? route('panel.resource', $key))->with('message', $message);
    }

    public function toggle(Request $request, string $key, int $id): RedirectResponse
    {
        $resource = $this->open($key, 'edit');
        $record = $this->manager->toggle($resource, $id, $request->has('active') ? $request->boolean('active') : null);

        return back()->with('message', '«'.$resource->title($record).'» '.($record->getAttribute('is_active') ? 'روشن شد.' : 'خاموش شد.'));
    }

    public function trash(Request $request, string $key, int $id): RedirectResponse
    {
        $resource = $this->open($key);
        try {
            $this->manager->trash($resource, $id, $request->filled('move_to') ? $request->integer('move_to') : null);
        } catch (DependencyException $e) {
            // پنل به‌جای خطای خشک، انتقال یا خاموش کردن را پیشنهاد می‌دهد
            return back()->with('dependency', ['id' => $id, 'message' => $e->getMessage(), 'targets' => array_map(fn ($value, $label): array => compact('value', 'label'), array_keys($e->targets), array_values($e->targets)), 'toggle' => $resource::toggleable()]);
        }

        return back()->with('message', $resource::trashable() ? 'به سطل زباله رفت و قابل بازگشت است.' : 'حذف شد.');
    }

    public function restore(string $key, int $id): RedirectResponse
    {
        $this->manager->restore($this->open($key), $id);

        return back()->with('message', 'بازگردانده شد.');
    }

    public function destroy(string $key, int $id): RedirectResponse
    {
        $this->manager->destroy($this->open($key), $id);

        return back()->with('message', 'برای همیشه حذف شد.');
    }

    public function duplicate(string $key, int $id): RedirectResponse
    {
        $copy = $this->manager->duplicate($this->open($key, 'edit'), $id);

        return redirect()->route('panel.resource.edit', [$key, $copy->getKey()])->with('message', 'کپی ساخته شد و فعلاً خاموش است. بعد از بررسی روشنش کنید.');
    }

    public function reorder(Request $request, string $key): RedirectResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'max:1000'], 'ids.*' => ['integer']]);
        $this->manager->reorder($this->open($key, 'edit'), array_values(array_map('intval', $data['ids'])));

        return back()->with('message', 'ترتیب ذخیره شد.');
    }

    public function bulk(Request $request, string $key): RedirectResponse
    {
        $data = $request->validate(['action' => ['required', 'string', 'max:40'], 'ids' => ['required', 'array', 'max:500'], 'ids.*' => ['integer'], 'input' => ['array']]);
        $result = $this->manager->bulk($this->open($key), $data['action'], $data['ids'], $data['input'] ?? []);
        $flash = ['message' => Fa::number($result['done']).' مورد انجام شد.'];
        if ($result['failed'] !== []) {
            $flash = ['error' => Fa::number($result['done']).' مورد انجام شد و '.Fa::number(count($result['failed'])).' مورد نه. '.collect($result['failed'])->unique()->take(2)->implode(' ')];
        }

        return back()->with($flash);
    }

    public function action(Request $request, string $key, int $id, string $action): RedirectResponse
    {
        $result = $this->manager->action($this->open($key), $action, $id, (array) $request->input('input', []));

        return back()->with(is_array($result) ? ['result' => $result] : ['message' => $result ?? 'انجام شد.']);
    }

    public function history(string $key, int $id): JsonResponse
    {
        return response()->json($this->manager->history($this->open($key), $id));
    }

    public function revert(string $key, int $id, int $log): RedirectResponse
    {
        $this->manager->revert($this->open($key, 'edit'), $id, $log);

        return back()->with('message', 'به مقدار قبلی برگشت.');
    }

    public function export(Request $request, string $key, Exchange $exchange): StreamedResponse
    {
        return $exchange->export($this->open($key), $this->params($request), $request->query('format') === 'json' ? 'json' : 'xlsx');
    }

    /** اول بررسی، بعد اجرا؛ مدیر پیش از ذخیره می‌بیند چند ردیف مشکل دارد. */
    public function import(Request $request, string $key, Exchange $exchange): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:10240', 'extensions:xlsx,csv,json'], 'dry' => ['boolean']], [], ['file' => 'فایل']);
        $resource = $this->open($key, 'edit');
        if (! $resource::creatable()) {
            throw new ShopException('این بخش ورودی اکسل ندارد.');
        }
        $file = $request->file('file');
        set_time_limit(280);

        return response()->json($exchange->import($resource, (string) $file->getRealPath(), strtolower($file->getClientOriginalExtension()), $request->boolean('dry', true)));
    }

    /** جستجوی سراسری (Ctrl+K) در بخش‌های پرکاربرد. */
    public function search(Request $request, ResourceRegistry $registry): JsonResponse
    {
        $term = trim((string) $request->query('q'));
        $out = [];
        if (mb_strlen($term) >= 2) {
            foreach (array_intersect(['users', 'services', 'orders', 'payments', 'products', 'servers', 'resellers'], array_keys($registry->visibleTo($this->admin()))) as $key) {
                $resource = $this->open($key);
                foreach ($this->manager->list($resource, ['search' => $term], 5)->items() as $record) {
                    $out[] = ['section' => $resource::plural(), 'icon' => $resource::icon(), 'color' => $resource::color(), 'title' => $resource->title($record), 'url' => $resource->url($record) ?? route('panel.resource', [$key, 'search' => $record->getKey()])];
                }
            }
        }

        return response()->json($out);
    }

    /** @return array<string,mixed> */
    private function params(Request $request): array
    {
        return ['search' => (string) $request->query('search', ''), 'filters' => array_filter((array) $request->query('filters', []), is_scalar(...)), 'sort' => (string) $request->query('sort', ''), 'dir' => (string) $request->query('dir', ''), 'trashed' => $request->boolean('trashed'), 'page' => max(1, (int) $request->query('page', '1'))];
    }

    private function open(string $key, string $ability = 'view'): Resource
    {
        return $this->manager->open($key, $this->admin(), $ability);
    }
}
