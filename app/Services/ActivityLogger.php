<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Admin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/** ثبت اینکه چه کسی، چه زمانی، چه چیزی را عوض کرد. */
final class ActivityLogger
{
    /** @var array{type:string,id:int,name:string}|null */
    private ?array $actor = null;

    public function actingAs(string $type, int $id, string $name): void
    {
        $this->actor = compact('type', 'id', 'name');
    }

    public function clear(): void
    {
        $this->actor = null;
    }

    /** @return array{type:string,id:int,name:string}|null */
    public function actor(): ?array
    {
        if ($this->actor !== null) {
            return $this->actor;
        }
        $admin = Auth::guard('admin')->user();

        return $admin instanceof Admin ? ['type' => 'admin', 'id' => $admin->id, 'name' => $admin->name] : null;
    }

    public function model(string $action, Model $model): void
    {
        if ($this->actor() === null) {
            return;
        }
        $hidden = method_exists($model, 'auditHidden') ? $model->auditHidden() : [];
        $before = $after = null;
        if ($action === 'updated') {
            $changed = Arr::except($model->getChanges(), $hidden);
            if ($changed === []) {
                return;
            }
            $after = $changed;
            $before = array_intersect_key($model->getRawOriginal(), $changed);
        } elseif ($action === 'created') {
            $after = Arr::except($model->getAttributes(), $hidden);
        } else {
            $before = Arr::except($model->getAttributes(), $hidden);
        }
        $this->write($action, $model, $before, $after);
    }

    /**
     * @param  array<string,mixed>|null  $before
     * @param  array<string,mixed>|null  $after
     */
    public function write(string $action, ?Model $subject = null, ?array $before = null, ?array $after = null): void
    {
        $actor = $this->actor();
        ActivityLog::query()->create([
            'actor_type' => $actor['type'] ?? 'system', 'actor_id' => $actor['id'] ?? null, 'actor_name' => $actor['name'] ?? 'سیستم', 'action' => $action,
            'subject_type' => $subject !== null ? Str::snake(class_basename($subject)) : null, 'subject_id' => $subject?->getKey(),
            'subject_label' => $subject !== null && method_exists($subject, 'auditLabel') ? Str::limit($subject->auditLabel(), 150) : null,
            'before' => $before, 'after' => $after, 'ip' => app()->runningInConsole() ? null : request()->ip(), 'created_at' => now(),
        ]);
    }
}
