<?php

declare(strict_types=1);

namespace App\Panel;

use App\Models\Admin;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class ResourceRegistry
{
    /** @var array<string, class-string<\App\Panel\Resource>> */
    private array $resources = [];

    /** @param class-string<\App\Panel\Resource> ...$classes */
    public function register(string ...$classes): void
    {
        foreach ($classes as $class) {
            $this->resources[$class::key()] = $class;
        }
    }

    /** @return array<string, class-string<\App\Panel\Resource>> */
    public function all(): array
    {
        return $this->resources;
    }

    public function make(string $key): Resource
    {
        $class = $this->resources[$key] ?? throw new NotFoundHttpException;

        return app($class);
    }

    /** @return array<string, class-string<\App\Panel\Resource>> فقط بخش‌هایی که این مدیر اجازه دیدنشان را دارد */
    public function visibleTo(Admin $admin): array
    {
        return array_filter($this->resources, fn (string $class): bool => $admin->allowed($class::permission().'.view') && (empty($admin->bot_ids) || ($class::scoped() && ! $class::hiddenFromBotAdmins())));
    }
}
