<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Rest;

use App\Exceptions\ApiException;
use App\Exceptions\ShopException;
use App\Http\Presenters\RestPresenter;
use App\Panel\DependencyException;
use App\Panel\Field;
use App\Panel\Filter;
use App\Panel\Resource;
use App\Panel\ResourceManager;
use App\Panel\ResourceRegistry;
use App\Services\Integrations\ApiContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/** بخش‌های پنل از راه API؛ مجوزها، اعتبارسنجی و محدودیت ربات همان قوانین پنل وب است. */
final class ResourceController
{
    public function __construct(private readonly ResourceManager $manager, private readonly ResourceRegistry $registry, private readonly RestPresenter $present) {}

    /** بخش‌هایی که این کلید اجازه دیدنشان را دارد. */
    public function sections(ApiContext $api): JsonResponse
    {
        $visible = array_filter($this->registry->visibleTo($api->actor), fn (string $class): bool => $class::inApi());

        return response()->json(['sections' => array_values(array_map(fn (string $class): array => ['key' => $class::key(), 'label' => $class::plural(), 'url' => url('api/v1/'.$class::key())], $visible))]);
    }

    public function schema(ApiContext $api, string $section): JsonResponse
    {
        return response()->json(['section' => $this->present->section($this->open($api, $section))]);
    }

    public function index(Request $request, ApiContext $api, string $section): JsonResponse
    {
        $resource = $this->open($api, $section);
        $data = $request->validate(['search' => ['nullable', 'string', 'max:100'], 'filter' => ['nullable', 'array'], 'active' => ['nullable', 'boolean'], 'sort' => ['nullable', 'string', 'max:40'], 'dir' => ['nullable', 'in:asc,desc'], 'trashed' => ['nullable', 'boolean'], 'page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:5', 'max:200'], 'with' => ['nullable', 'in:fields']]);
        if (! empty($data['trashed'])) {
            $this->manager->authorize($resource, 'delete');
        }
        $known = array_map(fn (Filter $f): string => $f->name, $resource->filters());
        if (($bad = array_diff(array_keys($data['filter'] ?? []), $known)) !== []) {
            throw new ApiException('فیلتر ناشناخته: '.implode('، ', $bad).'. فیلترهای این بخش: '.(implode('، ', $known) ?: 'هیچ'), 'unknown_filter');
        }
        $filters = [...($data['filter'] ?? []), ...(isset($data['active']) ? ['_active' => $request->boolean('active') ? '1' : '0'] : [])];
        $page = $this->manager->list($resource, ['search' => $data['search'] ?? '', 'filters' => $filters, 'sort' => $data['sort'] ?? null, 'dir' => $data['dir'] ?? 'desc', 'trashed' => $request->boolean('trashed'), 'page' => $data['page'] ?? 1], (int) ($data['per_page'] ?? 50));

        return response()->json(['data' => array_map(fn (Model $m): array => $this->present->record($resource, $m, ($data['with'] ?? '') === 'fields'), $page->items()), 'page' => $page->currentPage(), 'pages' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function show(ApiContext $api, string $section, int $id): JsonResponse
    {
        $resource = $this->open($api, $section);

        return $this->one($resource, $this->manager->find($resource, $id));
    }

    public function store(Request $request, ApiContext $api, string $section): JsonResponse
    {
        $resource = $this->open($api, $section, 'edit');
        $record = $this->manager->save($resource, null, $this->input($resource, null, $request));

        return $this->one($resource, $this->manager->find($resource, (int) $record->getKey()), 201);
    }

    /** فقط فیلدهایی که فرستاده شده‌اند تغییر می‌کنند. */
    public function update(Request $request, ApiContext $api, string $section, int $id): JsonResponse
    {
        $resource = $this->open($api, $section, 'edit');
        $input = $this->input($resource, $this->manager->find($resource, $id), $request);
        $this->manager->save($resource, $id, $input, array_keys($input));

        return $this->one($resource, $this->manager->find($resource, $id));
    }

    public function toggle(Request $request, ApiContext $api, string $section, int $id): JsonResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean']]);
        $resource = $this->open($api, $section, 'edit');

        return $this->one($resource, $this->manager->toggle($resource, $id, (bool) $data['active']));
    }

    public function destroy(Request $request, ApiContext $api, string $section, int $id): JsonResponse
    {
        $data = $request->validate(['move_to' => ['nullable', 'integer']]);
        $resource = $this->open($api, $section);
        try {
            $this->manager->trash($resource, $id, isset($data['move_to']) ? (int) $data['move_to'] : null);
        } catch (DependencyException $e) {
            throw new ApiException($e->getMessage(), 'has_dependents', 409, ['dependents' => (object) $e->dependents, 'move_to' => array_map(fn ($value, string $label): array => ['id' => (int) $value, 'label' => $label], array_keys($e->targets), array_values($e->targets))]);
        }

        return response()->json(['ok' => true]);
    }

    public function restore(ApiContext $api, string $section, int $id): JsonResponse
    {
        $resource = $this->open($api, $section);
        $this->manager->restore($resource, $id);

        return $this->one($resource, $this->manager->find($resource, $id));
    }

    public function action(Request $request, ApiContext $api, string $section, int $id, string $action): JsonResponse
    {
        $resource = $this->open($api, $section);
        $result = $this->manager->action($resource, $action, $id, $request->json()->all() ?: $request->post());
        $record = $this->manager->query($resource)->find($id);

        return response()->json(['message' => is_array($result) ? (string) ($result['message'] ?? 'انجام شد.') : ($result ?? 'انجام شد.'), 'result' => is_array($result) ? (object) Arr::except($result, 'message') : null, 'data' => $record !== null ? $this->present->record($resource, $record) : null]);
    }

    private function open(ApiContext $api, string $section, string $ability = 'view'): Resource
    {
        $class = $this->registry->all()[$section] ?? null;
        if ($class === null || ! $class::inApi()) {
            throw ApiException::notFound('این بخش');
        }

        return $this->manager->open($section, $api->actor, $ability);
    }

    private function one(Resource $resource, Model $record, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->present->record($resource, $record->loadMissing($resource->with()))], $status);
    }

    /**
     * نام فیلد هم به شکل نقطه‌ای (options.flow) و هم تودرتو پذیرفته می‌شود. فیلد ناشناخته خطا می‌دهد
     * تا غلط املایی بی‌صدا نادیده گرفته نشود.
     *
     * @return array<string,mixed>
     */
    private function input(Resource $resource, ?Model $record, Request $request): array
    {
        $body = $request->json()->all() ?: $request->post();
        $names = array_map(fn (Field $f): string => $f->name, $resource->fields($record));
        $out = $known = [];
        foreach ($names as $name) {
            $known[explode('.', $name)[0]] = true;
            if (array_key_exists($name, $body)) {
                $out[$name] = $body[$name];
                $known[$name] = true;
            } elseif (str_contains($name, '.') && Arr::has($body, $name)) {
                $out[$name] = Arr::get($body, $name);
            }
        }
        $unknown = array_diff(array_map(strval(...), array_keys($body)), array_map(strval(...), array_keys($known)));
        if ($unknown !== []) {
            throw new ApiException('فیلد ناشناخته: '.implode('، ', $unknown), 'unknown_field', 422, ['fields' => $names]);
        }
        if ($out === []) {
            throw new ShopException('هیچ فیلدی فرستاده نشده است.');
        }

        return $out;
    }
}
