<?php

declare(strict_types=1);

namespace App\Panel;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Exceptions\ShopException;
use App\Models\ActivityLog;
use App\Models\Admin;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Vpn\PanelException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** اجرای همه عملیات روی Resourceها با کنترل دسترسی. پنل وب، پنل داخل ربات و ورودی اکسل از همین کلاس استفاده می‌کنند. */
final class ResourceManager
{
    public function __construct(private readonly ResourceRegistry $registry, private readonly ActivityLogger $activity) {}

    public function open(string $key, Admin $admin, string $ability = 'view'): Resource
    {
        $resource = $this->registry->make($key)->as($admin);
        if (! $admin->allowed($resource::permission().'.'.$ability) || (! empty($admin->bot_ids) && (! $resource::scoped() || $resource::hiddenFromBotAdmins()))) {
            throw new AuthorizationException('به این بخش دسترسی ندارید.');
        }

        return $resource;
    }

    /** @return Builder<Model> */
    public function query(Resource $resource, bool $trashed = false): Builder
    {
        $model = $resource::model();
        $query = $model::query()->with($resource->with());
        if ($trashed && $resource::trashable()) {
            $query->withoutGlobalScope(SoftDeletingScope::class)->whereNotNull($query->qualifyColumn('deleted_at'));
        }
        $bots = $resource->admin()?->bot_ids;
        if (! empty($bots) && ! $resource->bypassesBotScope()) {
            $query->whereIn($query->qualifyColumn($resource::botKey()), array_map('intval', $bots));
        }
        $resource->query($query);

        return $query;
    }

    /**
     * @param  array<string,mixed>  $params  search، filters، sort، dir، trashed، per_page
     * @return LengthAwarePaginator<int, Model>
     */
    public function list(Resource $resource, array $params, int $perPage = 20): LengthAwarePaginator
    {
        $query = $this->query($resource, (bool) ($params['trashed'] ?? false));
        $this->search($query, $resource, trim((string) ($params['search'] ?? '')));
        foreach ($resource->filters() as $filter) {
            $value = $params['filters'][$filter->name] ?? null;
            if (is_scalar($value) && (string) $value !== '') {
                $filter->apply($query, (string) $value);
            }
        }
        $active = $params['filters']['_active'] ?? null;
        if ($resource::toggleable() && in_array((string) $active, ['0', '1'], true)) {
            $query->where($query->qualifyColumn('is_active'), $active === '1' || $active === 1);
        }
        $sort = collect($resource->columns())->first(fn (Column $c): bool => $c->name === ($params['sort'] ?? null) && $c->sortColumn() !== null);
        $sort !== null ? $query->orderBy($query->qualifyColumn((string) $sort->sortColumn()), ($params['dir'] ?? '') === 'asc' ? 'asc' : 'desc')->orderByDesc($query->qualifyColumn('id')) : $resource->order($query);

        return $query->paginate(max(5, min(200, $perPage)), ['*'], 'page', max(1, (int) ($params['page'] ?? 1)));
    }

    /** @param Builder<Model> $query */
    private function search(Builder $query, Resource $resource, string $term): void
    {
        if ($term === '') {
            return;
        }
        // جداسازی نویسه‌های خاص LIKE تا جستجوی «%» همه چیز را برنگرداند
        $like = '%'.addcslashes(Fa::normalize($term), '%_\\').'%';
        $query->where(function (Builder $q) use ($resource, $like, $term): void {
            foreach ($resource->search() as $column) {
                if (str_contains($column, '.')) {
                    [$relation, $field] = explode('.', $column, 2);
                    $q->orWhereHas($relation, fn (Builder $r) => $r->where($r->qualifyColumn($field), 'like', $like));
                } else {
                    $q->orWhere($q->qualifyColumn($column), 'like', $like);
                }
            }
            if (ctype_digit($id = Fa::en($term)) && strlen($id) < 19) {
                $q->orWhere($q->qualifyColumn('id'), (int) $id);
            }
        });
    }

    public function find(Resource $resource, int $id, bool $trashed = false): Model
    {
        return $this->query($resource, $trashed)->findOrFail($id);
    }

    /** @return array<string,mixed> */
    public function row(Resource $resource, Model $record): array
    {
        $row = ['id' => $record->getKey(), 'title' => $resource->title($record), 'url' => $resource->url($record), 'cells' => []];
        foreach ($resource->columns() as $column) {
            $row['cells'][$column->name] = $column->cell($record);
        }
        if ($resource::toggleable()) {
            $row['active'] = (bool) $record->getAttribute('is_active');
            // روشن است ولی به‌خاطر زمان‌بندی هنوز (یا دیگر) دیده نمی‌شود
            $row['scheduled'] = $row['active'] && method_exists($record, 'isLive') && ! $record->isLive();
        }
        $row['actions'] = array_values(array_map(fn (Action $a): string => $a->key, array_filter($resource->actions(), fn (Action $a): bool => $a->isRow() && $a->isVisible($record) && $this->can($resource, $a))));

        return $row;
    }

    private function can(Resource $resource, Action $action): bool
    {
        return $resource->admin()?->allowed($action->permissionFor($resource::permission())) ?? false;
    }

    /** @return array<string,mixed> */
    public function values(Resource $resource, ?Model $record): array
    {
        $values = [];
        foreach ($resource->fields($record) as $field) {
            $values[$field->name] = $record === null ? $field->getDefault() : $field->hydrate(data_get($record, $field->name));
        }

        return [...$values, ...$resource->extraValues($record)];
    }

    /**
     * @param  array<string,mixed>  $input  کلیدها همان نام فیلدها هستند (options.flow یعنی کلید flow در ستون JSON)
     * @param  list<string>|null  $only  ویرایش تک‌فیلدی از داخل ربات
     */
    public function save(Resource $resource, ?int $id, array $input, ?array $only = null): Model
    {
        [$record, $attributes, $data] = $this->prepare($resource, $id, $input, $only);

        return DB::transaction(function () use ($resource, $record, $attributes, $data): Model {
            $created = $record === null;
            $record === null ? $record = $resource->create($attributes, $data) : $record->update($attributes);
            $resource->saved($record, $data, $created);

            return $record;
        });
    }

    /**
     * همه بررسی‌های ذخیره (مجوز، اعتبارسنجی، قانون‌های هر بخش و دسترسی ربات) بدون نوشتن در دیتابیس.
     *
     * @param  array<string,mixed>  $input
     * @param  list<string>|null  $only
     * @return array{0:?Model, 1:array<string,mixed>, 2:array<string,mixed>}
     */
    public function prepare(Resource $resource, ?int $id, array $input, ?array $only = null): array
    {
        $this->authorize($resource, 'edit');
        if ($id === null ? ! $resource->canCreate() : ! $resource::editable()) {
            throw new ShopException('این بخش قابل ویرایش نیست.');
        }
        $record = $id !== null ? $this->find($resource, $id) : null;
        if ($record === null) {
            $input += $this->values($resource, null); // ستونی که در اکسل یا فرم نیامده، مقدار پیش‌فرض فرم را می‌گیرد
        }
        $fields = array_values(array_filter($resource->fields($record), fn (Field $f): bool => $only === null || in_array($f->name, $only, true)));
        $data = $this->validate($fields, $input, $record);
        $attributes = $resource->saving($this->attributes($resource, $fields, $data, $record), $record);
        $this->guardBot($resource, $attributes, $record);
        $this->guardUsers($resource, $fields, $attributes, $record);

        return [$record, $attributes, $data];
    }

    /**
     * @param  list<Field>  $fields
     * @param  array<string,mixed>  $input
     * @return array<string,mixed> فقط فیلدهای قابل نمایش و معتبر
     */
    public function validate(array $fields, array $input, ?Model $record = null): array
    {
        $clean = $rules = $labels = [];
        foreach ($fields as $field) {
            $value = $field->clean($input[$field->name] ?? null);
            if (! $this->isShown($field, $input, $fields, $record)) {
                continue;
            }
            if ($field->type === 'secret' && $value === Field::MASK) {
                continue; // کاربر مقدار محرمانه قبلی را تغییر نداده است
            }
            $clean[$field->name] = $value;
            $rules += $field->validation($record);
            if (isset($field->toArray()['showIf']) && $field->isRequired()) {
                $rules[$field->name][0] = 'required';
            }
            $labels[$field->name] = $field->label;
        }
        $validated = Validator::make(Arr::undot($clean), $rules, [], $labels)->validate();
        $out = [];
        foreach (array_keys($clean) as $name) {
            $out[$name] = data_get($validated, $name);
        }

        return $out;
    }

    /**
     * @param  array<string,mixed>  $input
     * @param  list<Field>  $all
     */
    private function isShown(Field $field, array $input, array $all, ?Model $record): bool
    {
        $condition = $field->toArray()['showIf'] ?? null;
        if ($condition === null) {
            return true;
        }
        $current = array_key_exists($condition['field'], $input) ? $input[$condition['field']] : data_get($record, $condition['field']);

        return in_array(is_bool($current) ? $current : (string) $current, array_map(fn ($v) => is_bool($v) ? $v : (string) $v, $condition['values']), true)
            || (is_bool($condition['values'][0] ?? null) && (bool) $current === $condition['values'][0]);
    }

    /**
     * @param  list<Field>  $fields
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function attributes(Resource $resource, array $fields, array $data, ?Model $record): array
    {
        $out = [];
        // خالی گذاشتن فیلدی که ستونش نمی‌تواند خالی باشد، یعنی مقدار پیش‌فرض همان ستون
        $defaults = (new ($resource::model()))->getAttributes();
        foreach ($fields as $field) {
            if (! array_key_exists($field->name, $data) || $field->isVirtual()) {
                continue;
            }
            $value = $field->dehydrate($data[$field->name]);
            if (! str_contains($field->name, '.')) {
                $out[$field->name] = $value ?? $defaults[$field->name] ?? null;

                continue;
            }
            [$column, $path] = explode('.', $field->name, 2);
            $out[$column] ??= (array) ($record?->getAttribute($column) ?? []);
            data_set($out[$column], $path, $value);
        }

        return $out;
    }

    /** @param array<string,mixed> $attributes */
    private function guardBot(Resource $resource, array $attributes, ?Model $record): void
    {
        $bots = array_map('intval', $resource->admin()->bot_ids ?? []);
        if ($bots === []) {
            return;
        }
        $key = $resource::botKey();
        $botId = $attributes[$key] ?? $record?->getAttribute($key);
        if ($botId === null || ! in_array((int) $botId, $bots, true)) {
            throw new AuthorizationException('به این ربات دسترسی ندارید.');
        }
    }

    /**
     * کاربر انتخاب‌شده باید مشتری یکی از ربات‌های مجاز و همان ربات رکورد باشد.
     *
     * @param  list<Field>  $fields
     * @param  array<string,mixed>  $attributes
     */
    private function guardUsers(Resource $resource, array $fields, array $attributes, ?Model $record): void
    {
        $bots = array_map('intval', $resource->admin()->bot_ids ?? []);
        $owner = $attributes[$resource::botKey()] ?? $record?->getAttribute($resource::botKey());
        foreach ($fields as $field) {
            $id = $field->type === 'user' ? ($attributes[$field->name] ?? null) : null;
            if ($id === null) {
                continue;
            }
            $botId = (int) User::query()->whereKey($id)->value('bot_id');
            if (($bots !== [] && ! in_array($botId, $bots, true)) || ($owner !== null && $resource::botKey() === 'bot_id' && (int) $owner !== $botId)) {
                throw new ShopException('این کاربر عضو ربات انتخاب‌شده نیست.');
            }
        }
    }

    public function toggle(Resource $resource, int $id, ?bool $active = null): Model
    {
        $this->authorize($resource, 'edit');
        if (! $resource::toggleable()) {
            throw new ShopException('این مورد خاموش و روشن ندارد.');
        }
        $record = $this->find($resource, $id);
        $resource->toggle($record, $active ?? ! $record->getAttribute('is_active'));

        return $record->refresh();
    }

    /** حذف موقت؛ اگر چیزی به رکورد وصل باشد یا منتقل می‌شود یا حذف متوقف می‌شود. */
    public function trash(Resource $resource, int $id, ?int $moveTo = null): void
    {
        $this->authorize($resource, 'delete');
        if (! $resource::deletable()) {
            throw new ShopException('این بخش قابل حذف نیست.');
        }
        $record = $this->find($resource, $id);
        DB::transaction(function () use ($resource, $record, $moveTo): void {
            if ($moveTo !== null && array_key_exists($moveTo, $resource->moveTargets($record))) {
                $resource->move($record, $moveTo);
            }
            $dependents = array_filter($resource->dependents($record));
            if ($dependents !== []) {
                throw new DependencyException($dependents, $resource->moveTargets($record));
            }
            $resource->trash($record);
        });
    }

    public function restore(Resource $resource, int $id): void
    {
        $this->authorize($resource, 'delete');
        $resource->restore($this->find($resource, $id, true));
    }

    /** حذف دائمی فقط برای مدیر کل. */
    public function destroy(Resource $resource, int $id): void
    {
        if (! $resource->admin()?->isSuper()) {
            throw new AuthorizationException('حذف دائمی فقط برای مدیر کل مجاز است.');
        }
        $record = $this->find($resource, $id, true);
        $dependents = array_filter($resource->dependents($record));
        if ($dependents !== []) {
            throw new DependencyException($dependents);
        }
        DB::transaction(fn () => $resource->destroy($record));
    }

    public function duplicate(Resource $resource, int $id): Model
    {
        $this->authorize($resource, 'edit');
        if (! $resource::duplicable()) {
            throw new ShopException('این مورد قابل کپی نیست.');
        }
        $original = $this->find($resource, $id);
        if (! $resource->duplicableRecord($original)) {
            throw new ShopException('این مورد قابل کپی نیست.');
        }

        return DB::transaction(function () use ($resource, $original): Model {
            // شمارنده‌هایی مثل products_count فقط در کوئری ساخته می‌شوند و ستون جدول نیستند
            $computed = array_values(array_diff(array_keys($original->getAttributes()), Schema::getColumnListing($original->getTable())));
            $copy = $original->replicate([...$resource->notDuplicated(), ...$computed]);
            foreach (['name', 'title'] as $column) {
                if (! empty($original->getAttribute($column))) {
                    $copy->setAttribute($column, Str::limit((string) $original->getAttribute($column), 60, '').' (کپی)');
                    break;
                }
            }
            if ($resource::toggleable()) {
                $copy->setAttribute('is_active', false); // کپی تا وقتی مدیر بررسی نکرده دیده نمی‌شود
            }
            $copy->setRelations([]);
            $copy->save();
            $resource->duplicated($copy, $original);

            return $copy;
        });
    }

    /** @param list<int> $ids */
    public function reorder(Resource $resource, array $ids): void
    {
        $this->authorize($resource, 'edit');
        if (! $resource::sortable()) {
            throw new ShopException('این فهرست ترتیب ندارد.');
        }
        $allowed = $this->query($resource)->whereKey($ids)->pluck('id')->all();
        DB::transaction(function () use ($resource, $ids, $allowed): void {
            foreach (array_values(array_intersect($ids, $allowed)) as $position => $id) {
                $resource::model()::query()->whereKey($id)->toBase()->update(['sort' => $position + 1]);
            }
        });
        $this->activity->write('reordered', null, null, ['resource' => $resource::key(), 'ids' => $ids]);
    }

    /**
     * عملیات گروهی؛ شکست یک مورد بقیه را متوقف نمی‌کند.
     *
     * @param  list<int>  $ids
     * @param  array<string,mixed>  $input
     * @return array{done:int, failed:array<int,string>}
     */
    public function bulk(Resource $resource, string $action, array $ids, array $input = []): array
    {
        $done = 0;
        $failed = [];
        foreach (array_slice(array_unique(array_map('intval', $ids)), 0, 500) as $id) {
            try {
                match ($action) {
                    'enable' => $this->toggle($resource, $id, true), 'disable' => $this->toggle($resource, $id, false), 'trash' => $this->trash($resource, $id), 'restore' => $this->restore($resource, $id), 'destroy' => $this->destroy($resource, $id),
                    default => $this->action($resource, $action, $id, $input),
                };
                $done++;
            } catch (ShopException|PanelException $e) {
                $failed[$id] = $e->getMessage();
            }
        }

        return compact('done', 'failed');
    }

    /**
     * @param  array<string,mixed>  $input
     * @return string|array<string,mixed>|null
     */
    public function action(Resource $resource, string $key, int $id, array $input = []): string|array|null
    {
        $action = collect($resource->actions())->first(fn (Action $a): bool => $a->key === $key) ?? throw new ShopException('این عملیات وجود ندارد.');
        if (! $this->can($resource, $action)) {
            throw new AuthorizationException('به این عملیات دسترسی ندارید.');
        }
        $record = $this->find($resource, $id);
        if (! $action->isVisible($record)) {
            throw new ShopException('این عملیات برای این مورد ممکن نیست.');
        }
        /** @var Admin $admin */
        $admin = $resource->admin();

        return $action->run($record, $this->validate($action->getFields(), $input), $admin);
    }

    /** @return list<array<string,mixed>> */
    public function history(Resource $resource, int $id): array
    {
        $record = $this->query($resource)->withoutGlobalScope(SoftDeletingScope::class)->findOrFail($id);
        $labels = collect($resource->fields($record))->mapWithKeys(fn (Field $f): array => [explode('.', $f->name)[0] => $f->label]);
        $names = ['created' => 'ساخته شد', 'updated' => 'ویرایش شد', 'trashed' => 'به سطل زباله رفت', 'restored' => 'بازگردانده شد', 'deleted' => 'حذف شد'];

        return array_values(ActivityLog::query()->where('subject_type', Str::snake(class_basename($record)))->where('subject_id', $record->getKey())->orderByDesc('id')->limit(100)->get()->map(fn (ActivityLog $log): array => [
            'id' => $log->id, 'action' => $names[$log->action] ?? $log->action, 'actor' => $log->actor_name, 'date' => Jalali::format($log->created_at), 'ip' => $log->ip,
            'changes' => collect($log->after ?? [])->map(fn ($after, string $key): array => ['label' => $labels[$key] ?? $key, 'before' => self::brief($log->before[$key] ?? null), 'after' => self::brief($after)])->values()->all(),
            'revertable' => $log->action === 'updated' && ! empty($log->before) && $resource::editable(),
        ])->all());
    }

    /** بازگشت به مقدارهای پیش از یک ویرایش. */
    public function revert(Resource $resource, int $id, int $logId): Model
    {
        $this->authorize($resource, 'edit');
        $record = $this->find($resource, $id);
        $log = ActivityLog::query()->where('subject_type', Str::snake(class_basename($record)))->where('subject_id', $id)->where('action', 'updated')->findOrFail($logId);
        $columns = Schema::getColumnListing($record->getTable());
        $before = array_intersect_key($log->before ?? [], array_flip($columns));
        if ($before === [] || ! $resource::editable()) {
            throw new ShopException('این تغییر قابل بازگشت نیست.');
        }
        $this->guardBot($resource, $before, $record);
        if (array_key_exists('is_active', $before)) {
            // خاموش و روشن شدن ممکن است روی پنل VPN هم اثر داشته باشد
            $resource->toggle($record, (bool) $before['is_active']);
            unset($before['is_active']);
        }
        $record->setRawAttributes([...$record->getAttributes(), ...array_map(fn ($v) => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v, $before)])->save();

        return $record->refresh();
    }

    public function authorize(Resource $resource, string $ability): void
    {
        if (! $resource->admin()?->allowed($resource::permission().'.'.$ability) || ($resource::hiddenFromBotAdmins() && ! empty($resource->admin()?->bot_ids))) {
            throw new AuthorizationException('اجازه این کار را ندارید.');
        }
    }

    /** @return array<string,mixed> */
    public function schema(Resource $resource): array
    {
        $can = fn (string $ability): bool => $resource->admin()?->allowed($resource::permission().'.'.$ability) ?? false;

        return [
            'key' => $resource::key(), 'label' => $resource::label(), 'plural' => $resource::plural(), 'icon' => $resource::icon(), 'color' => $resource::color(), 'help' => $resource::help(), 'links' => $resource::links(),
            'can' => ['create' => $resource->canCreate() && $can('edit') && ($resource::botKey() !== 'id' || ($resource->admin()->bot_ids ?? []) === []), 'edit' => $resource::editable() && $can('edit'), 'toggle' => $resource::toggleable() && $can('edit'), 'delete' => $resource::deletable() && $can('delete'), 'destroy' => $resource->admin()?->isSuper() ?? false, 'duplicate' => $resource::duplicable() && $can('edit'), 'sort' => $resource::sortable() && $can('edit'), 'trash' => $resource::trashable() && $can('delete'), 'history' => $resource::auditable(), 'import' => $resource::creatable() && $can('edit')],
            'columns' => array_map(fn (Column $c): array => $c->toArray(), $resource->columns()), 'iconActions' => $resource::iconActions(), 'filters' => array_map(fn (Filter $f): array => $f->toArray(), $resource->filters()),
            'actions' => array_values(array_map(fn (Action $a): array => [...$a->toArray(), 'bulk' => $a->isBulk()], array_filter($resource->actions(), fn (Action $a): bool => $this->can($resource, $a)))),
        ];
    }

    private static function brief(mixed $value): string
    {
        return match (true) {
            $value === null || $value === '' => '—', is_bool($value) => $value ? 'بله' : 'خیر', is_array($value) => Str::limit((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 200), default => Str::limit((string) $value, 200),
        };
    }
}
