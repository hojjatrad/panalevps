<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Hooks\Hooks;
use App\Models\TicketMessage;
use App\Services\Bots\BotManager;
use App\Services\Support\TicketService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** پوسته مینی‌اپ و دکمه آن در تلگرام. خود داده‌ها در ClientApiTest آزموده می‌شوند. */
final class MiniAppTest extends TestCase
{
    public function test_page_opens_inside_telegram_only_for_live_bots(): void
    {
        $bot = $this->bot(['name' => 'فروشگاه من', 'color' => '#0ea5e9']);
        $page = $this->get('/tg/'.$bot->id)->assertOk()->assertSee('"color":"#0ea5e9"', false)->assertSee('"api":"\/tg-api\/v1"', false);
        // دکمه‌های قدیمی ربات هم کار کنند
        $this->get('/miniapp/'.$bot->id)->assertOk();
        $policy = (string) $page->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('https://web.telegram.org', $policy);
        $this->assertStringNotContainsString('unsafe-eval', $policy);
        $this->assertStringNotContainsString('telegram.org/js', (string) $page->getContent(), 'کتابخانه تلگرام باید همراه برنامه باشد؛ telegram.org در ایران باز نمی‌شود');
        // توکن ربات هیچ‌وقت به مرورگر نمی‌رسد
        $this->assertStringNotContainsString((string) $bot->token, (string) $page->getContent());

        $this->settings(['mini.enabled' => false], $bot->id);
        $this->get('/tg/'.$bot->id)->assertNotFound();
        $this->get('/tg/'.$this->bot(['is_active' => false])->id)->assertNotFound();
        $this->get('/app/999')->assertNotFound();
    }

    public function test_menu_button_follows_the_setting(): void
    {
        config(['app.url' => 'https://shop.test']);
        $bot = $this->bot();
        app(BotManager::class)->setWebhook($bot);
        $button = fn (): array => array_values(array_filter($this->telegram->calls, fn (array $c): bool => $c['method'] === 'setChatMenuButton'));
        $this->assertSame(['type' => 'web_app', 'text' => 'پنل من', 'web_app' => ['url' => 'https://shop.test/tg/'.$bot->id]], $button()[0]['params']['menu_button']);

        $this->settings(['mini.button' => 'فروشگاه'], $bot->id);
        app(Hooks::class)->fire('settings.changed', $bot->id, ['mini.button']);
        $this->assertSame('فروشگاه', $button()[1]['params']['menu_button']['text']);

        $this->settings(['mini.enabled' => false]);
        app(Hooks::class)->fire('settings.changed', 0, ['mini.enabled']);
        $this->assertSame(['type' => 'commands'], $button()[2]['params']['menu_button']);

        app(Hooks::class)->fire('settings.changed', 0, ['general.brand']);
        $this->assertCount(3, $button(), 'تنظیم‌های دیگر نباید تلگرام را صدا بزنند');
    }

    public function test_attachment_from_telegram_is_downloaded_once(): void
    {
        Storage::fake('local');
        $user = $this->user($this->bot());
        $ticket = app(TicketService::class)->open($user, null, 'عکس خطا', ['type' => 'photo', 'id' => 'FILE1']);
        $message = TicketMessage::query()->where('ticket_id', $ticket->id)->sole();
        $jpeg = (string) base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=');
        $this->telegram->respond('getFile', fn (): array => ['ok' => true, 'result' => ['file_path' => 'photos/1.jpg', 'file_size' => strlen($jpeg)]]);
        Http::fake(['*/file/bot*' => Http::sequence()->push($jpeg)->push('', 500)]);
        $path = app(TicketService::class)->attachment($message);
        $this->assertStringEndsWith('.jpg', (string) $path);
        Storage::disk('local')->assertExists((string) $path);
        $this->assertSame($path, app(TicketService::class)->attachment($message->fresh()), 'بار دوم از دیسک خوانده می‌شود');

        // فایلی که تلگرام دیگر نمی‌دهد، صفحه را خراب نمی‌کند
        $gone = TicketMessage::query()->create(['ticket_id' => $ticket->id, 'sender' => 'user', 'sender_name' => 'x', 'file_id' => 'FILE2', 'file_type' => 'photo', 'created_at' => now()]);
        $this->assertNull(app(TicketService::class)->attachment($gone));
    }
}
