<?php

declare(strict_types=1);

namespace Tests;

use App\Models\Admin;
use App\Models\Bot;
use App\Models\Role;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Testing\TestResponse;

abstract class PanelTestCase extends TestCase
{
    protected Bot $shop;

    protected Admin $boss;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seed(DatabaseSeeder::class);
        $this->shop = $this->bot(['name' => 'فروشگاه', 'username' => 'myshop_bot', 'webhook_set_at' => now()]);
        $this->boss = $this->admin('super');
    }

    protected function admin(string $role, array $attributes = []): Admin
    {
        return Admin::query()->create([...['role_id' => Role::query()->where('slug', $role)->value('id'), 'name' => $role, 'email' => $role.random_int(1, 1 << 30).'@shop.test', 'password' => 'S3cret!pass'], ...$attributes])->refresh();
    }

    protected function acting(?Admin $admin = null): static
    {
        $this->flushSession(); // هر مدیر نشست خودش را دارد

        return $this->actingAs($admin ?? $this->boss, 'admin');
    }

    /** @param array<string,mixed> $values */
    protected function save(string $section, array $values, ?int $id = null): TestResponse
    {
        $url = '/panel/r/'.$section.($id !== null ? '/'.$id : '');

        return $id !== null ? $this->put($url, ['values' => $values]) : $this->post($url, ['values' => $values]);
    }
}
