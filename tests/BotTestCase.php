<?php

declare(strict_types=1);

namespace Tests;

use App\Models\Admin;
use App\Models\Bot;
use App\Models\Role;
use App\Telegram\Api\Transport;
use Database\Seeders\DatabaseSeeder;
use Tests\Support\Chatter;
use Tests\Support\TelegramSimulator;

/** پایه تست‌های گفتگو با ربات؛ همه چیز از مسیر واقعی آپدیت‌ها می‌گذرد. */
abstract class BotTestCase extends TestCase
{
    protected TelegramSimulator $sim;

    protected Bot $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sim = new TelegramSimulator;
        $this->app->instance(Transport::class, $this->sim);
        $this->seed(DatabaseSeeder::class);
        $this->shop = $this->bot(['name' => 'فروشگاه', 'username' => 'myshop_bot']);
        $this->settings(['bot.rate_limit' => 100000]);
    }

    /** @param list<string> $expected */
    protected function chatter(string $name = 'سارا', ?Bot $bot = null, ?int $id = null, array $expected = []): Chatter
    {
        return new Chatter($this->sim, $bot ?? $this->shop, $id ?? random_int(100000, 99999999), $name, $expected);
    }

    protected function admin(string $role = 'super', ?int $telegramId = null, string $name = 'مدیر'): Admin
    {
        return Admin::query()->create(['role_id' => Role::query()->where('slug', $role)->value('id'), 'name' => $name, 'email' => bin2hex(random_bytes(4)).'@shop.test', 'password' => 'S3cret!pass', 'telegram_id' => $telegramId])->refresh();
    }

    /** JPEG کوچک و معتبر؛ هر بار متفاوت */
    protected static function jpeg(string $salt = ''): string
    {
        return base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=').$salt;
    }
}
