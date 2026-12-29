<?php

declare(strict_types=1);

namespace Tests\Feature\Panel;

use App\Core\Settings\Settings;
use App\Enums\TxType;
use App\Models\Admin;
use App\Models\BotButton;
use App\Models\BotText;
use App\Models\Payment;
use App\Models\ProductPrice;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Orders\OrderService;
use App\Services\Resellers\ResellerService;
use App\Services\Support\TicketService;
use App\Services\WalletService;
use App\Telegram\Api\Transport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\PanelTestCase;
use Tests\Support\TelegramSimulator;

final class PagesTest extends PanelTestCase
{
    public function test_settings_global_and_per_bot_with_inheritance(): void
    {
        $this->acting()->post('/panel/settings/general', ['values' => ['general.brand' => 'برند کل', 'general.support' => '@help', 'general.maintenance' => false, 'appearance.primary' => '#10b981']])->assertSessionHasNoErrors();
        $this->assertSame('برند کل', setting('general.brand', '', $this->shop->id));
        $this->post('/panel/settings/general?bot='.$this->shop->id, ['values' => ['general.brand' => 'برند ربات', 'appearance.primary' => '#000000']])->assertSessionHasNoErrors();
        $this->assertSame('برند ربات', setting('general.brand', '', $this->shop->id));
        $this->assertSame('برند کل', app(Settings::class)->global('general.brand'));
        $this->assertSame('#10b981', setting('appearance.primary', '', $this->shop->id), 'ظاهر پنل برای هر ربات جدا نیست');
        $this->post('/panel/settings/reset?bot='.$this->shop->id, ['key' => 'general.brand'])->assertRedirect();
        $this->assertSame('برند کل', setting('general.brand', '', $this->shop->id));
        $this->post('/panel/settings/credentials', ['values' => ['credentials.pattern' => 'بدون متغیر']])->assertSessionHasErrors('credentials.pattern');
    }

    public function test_secret_setting_is_encrypted_and_masked(): void
    {
        $this->acting()->post('/panel/settings/backup', ['values' => ['backup.enabled' => true, 'backup.hours' => 12, 'backup.keep' => 5, 'backup.password' => 'Zip-Pass-1']])->assertSessionHasNoErrors();
        $this->assertSame('Zip-Pass-1', setting('backup.password'));
        $this->assertStringNotContainsString('Zip-Pass-1', (string) Setting::query()->where('key', 'backup.password')->value('value'));
        $this->get('/panel/settings/backup')->assertOk()->assertDontSee('Zip-Pass-1');
        $this->post('/panel/settings/backup', ['values' => ['backup.enabled' => true, 'backup.hours' => 24, 'backup.keep' => 5, 'backup.password' => '••••••••']]);
        $this->assertSame(['Zip-Pass-1', 24], [setting('backup.password'), setting('backup.hours')]);
    }

    public function test_texts_refuse_broken_html_and_reset(): void
    {
        $this->acting()->post('/panel/texts', ['key' => 'start.welcome', 'value' => '<b>سلام'])->assertSessionHasErrors('value');
        $this->post('/panel/texts', ['key' => 'start.welcome', 'value' => 'سلام <h1>x</h1>'])->assertSessionHasErrors('value');
        $this->post('/panel/texts', ['key' => 'nope.nope', 'value' => 'x'])->assertSessionHas('error');
        $this->post('/panel/texts', ['key' => 'start.welcome', 'value' => '<b>درود {name}</b>'])->assertSessionHasNoErrors();
        $this->assertSame('<b>درود علی</b>', bt('start.welcome', ['name' => 'علی']));
        $this->post('/panel/texts', ['key' => 'start.welcome', 'value' => ''])->assertSessionHasNoErrors();
        $this->assertSame(0, BotText::query()->count());
        $this->assertStringContainsString('سلام علی', bt('start.welcome', ['name' => 'علی', 'brand' => 'x']));
    }

    public function test_menu_builder_arranges_customizes_and_resets(): void
    {
        $ids = BotButton::query()->orderBy('id')->pluck('id')->all();
        $this->acting()->post('/panel/menu/arrange', ['rows' => [[$ids[2], $ids[0]], [$ids[1]]]])->assertRedirect();
        $this->assertSame([[0, 0], [0, 1], [1, 0]], [[BotButton::query()->findOrFail($ids[2])->row, BotButton::query()->findOrFail($ids[2])->sort], [BotButton::query()->findOrFail($ids[0])->row, BotButton::query()->findOrFail($ids[0])->sort], [BotButton::query()->findOrFail($ids[1])->row, BotButton::query()->findOrFail($ids[1])->sort]]);
        $this->post('/panel/menu/customize', ['bot' => $this->shop->id])->assertRedirect();
        $this->assertSame(count($ids), BotButton::query()->where('bot_id', $this->shop->id)->count());
        $this->post('/panel/menu/reset', ['bot' => $this->shop->id])->assertRedirect();
        $this->assertSame(0, BotButton::query()->where('bot_id', $this->shop->id)->count());
    }

    public function test_ticket_reply_reaches_the_user_and_internal_note_does_not(): void
    {
        $sim = new TelegramSimulator;
        $this->app->instance(Transport::class, $sim);
        $user = $this->user($this->shop, ['telegram_id' => 4242])->load('bot');
        $ticket = app(TicketService::class)->open($user, null, 'مشکل دارم');
        $this->acting($this->admin('support'));
        $this->get('/panel/tickets/'.$ticket->id)->assertOk();
        $this->post("/panel/tickets/{$ticket->id}/reply", ['body' => 'مشتری بدقلق', 'internal' => true])->assertRedirect();
        $this->assertArrayNotHasKey('4242', $sim->chats);
        $this->post("/panel/tickets/{$ticket->id}/reply", ['body' => 'سلام {name} & <خوش آمدید>', 'close' => true])->assertRedirect();
        $this->assertStringContainsString('سلام علی &amp; &lt;خوش آمدید&gt;', implode("\n", array_column($sim->chats['4242'], 'text')));
        $this->assertSame('closed', Ticket::query()->sole()->status);
        $this->assertSame([], $sim->violations);
    }

    public function test_prices_for_a_reseller_bot(): void
    {
        $product = $this->product();
        $owner = $this->user($this->shop);
        $reseller = app(ResellerService::class)->create($owner);
        $bot = $this->bot(['type' => 'reseller', 'reseller_id' => $reseller->id]);
        app(ResellerService::class)->syncAccess($reseller);
        $login = Admin::query()->findOrFail($reseller->admin_id);
        $this->acting($login)->get('/panel/prices')->assertOk()->assertInertia(fn ($page) => $page->where('wholesale', true)->where('rows.0.wholesale', 100000));
        $this->post('/panel/prices', ['bot' => $bot->id, 'rows' => [['id' => $product->id, 'price' => 130000, 'hidden' => false]]])->assertRedirect();
        $this->assertSame(130000, ProductPrice::query()->sole()->price);
        $this->post('/panel/prices', ['bot' => $this->shop->id, 'rows' => [['id' => $product->id, 'price' => 1, 'hidden' => false]]])->assertSessionHas('error');
        $this->assertSame(1, ProductPrice::query()->count());
    }

    public function test_reseller_panel_only_shows_his_own_business(): void
    {
        $reseller = app(ResellerService::class)->create($this->user($this->shop));
        $bot = $this->bot(['name' => 'ربات پارسا', 'type' => 'reseller', 'reseller_id' => $reseller->id]);
        app(ResellerService::class)->syncAccess($reseller);
        $login = Admin::query()->findOrFail($reseller->admin_id);
        $stranger = $this->user($this->shop, ['first_name' => 'مشتری‌اصلی']);
        $this->acting($login)->get('/panel')->assertOk();
        foreach (['users', 'services', 'orders', 'payments', 'coupons', 'buttons', 'bots', 'product-prices', 'payment-methods', 'bank-cards', 'broadcasts'] as $key) {
            $this->get('/panel/r/'.$key)->assertOk()->assertDontSee('مشتری‌اصلی');
        }
        foreach (['/r/servers', '/r/admins', '/r/products', '/r/activity', '/modules', '/backups', '/updates', '/health', '/servers/connect', '/users/'.$stranger->id, '/settings/general?bot='.$this->shop->id] as $path) {
            $this->assertContains($this->get('/panel'.$path)->status(), [403, 404], $path);
        }
        $this->post('/panel/settings/general?bot='.$this->shop->id, ['values' => ['general.brand' => 'هک']])->assertSessionHas('error');
        $this->post('/panel/settings/security', ['values' => ['security.force_2fa' => true]])->assertStatus(404);
        $this->post('/panel/settings/general', ['values' => ['general.brand' => 'پارسا']])->assertSessionHasNoErrors();
        $this->assertSame('پارسا', setting('general.brand', '', $bot->id));
        $this->assertNotSame('پارسا', app(Settings::class)->global('general.brand'));
        $this->getJson('/panel/users/pick?q=مشتری')->assertOk()->assertJsonCount(0);
        $this->getJson('/panel/search?q=مشتری‌اصلی')->assertOk()->assertJsonCount(0);
    }

    public function test_roles_open_only_their_sections(): void
    {
        $server = $this->server();
        foreach (['sales' => [['r/orders', 200], ['r/products', 200], ['r/servers', 403], ['settings', 403], ['r/admins', 403], ['tickets', 403]], 'support' => [['tickets', 200], ['r/users', 200], ['r/servers', 200], ['r/payment-methods', 200], ['reports', 403], ['r/coupons', 403], ['backups', 403]], 'accountant' => [['reports', 200], ['r/payments', 200], ['r/products', 403], ['tickets', 403], ['modules', 403]]] as $role => $pages) {
            $this->acting($this->admin($role));
            foreach ($pages as [$path, $status]) {
                $this->get('/panel/'.$path)->assertStatus($status);
            }
        }
        // دیدن بدون ویرایش: دکمه‌ها پنهان‌اند و درخواست مستقیم هم رد می‌شود
        $this->acting($this->admin('support'))->post('/panel/r/servers/'.$server->id.'/toggle', ['active' => false])->assertSessionHas('error');
        $this->assertTrue($server->refresh()->is_active);
        $this->delete('/panel/r/servers/'.$server->id.'/force')->assertSessionHas('error');
        $user = $this->user($this->shop);
        $this->post("/panel/r/users/{$user->id}/action/balance", ['input' => ['direction' => 'up', 'amount' => 1000]])->assertSessionHas('error');
        $this->assertSame(0, User::query()->findOrFail($user->id)->balance);
    }

    public function test_uploads_accept_only_real_images(): void
    {
        Storage::fake('public');
        $this->acting();
        // نسخه fake لاراول نوع فایل را از نامش حدس می‌زند؛ اینجا فایل واقعی لازم است
        $file = function (string $name, string $content): UploadedFile {
            $path = (string) tempnam(sys_get_temp_dir(), 'up');
            file_put_contents($path, $content);

            return new UploadedFile($path, $name, null, null, true);
        };
        $png = $file('logo.php', (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
        $path = $this->postJson('/panel/upload', ['file' => $png])->assertOk()->json('path');
        $this->assertMatchesRegularExpression('#^uploads/\d{4}-\d\d/[a-z0-9]{32}\.png$#', $path);
        $this->get('/media/'.substr($path, 8))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->postJson('/panel/upload', ['file' => $file('a.png', '<?php echo 1;')])->assertStatus(422);
        $this->postJson('/panel/upload', ['file' => $file('a.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')])->assertStatus(422);
        $this->get('/media/../../.env')->assertNotFound();
    }

    public function test_receipt_is_private(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('receipts/2026-12/abc.jpg', "\xFF\xD8\xFF\xE0test");
        $method = $this->method('card', ['title' => 'کارت']);
        $payment = Payment::query()->create(['bot_id' => $this->shop->id, 'user_id' => $this->user($this->shop)->id, 'payment_method_id' => $method->id, 'gateway' => 'card', 'status' => 'review', 'amount' => 1000, 'payable_rial' => 10000, 'receipt' => 'receipts/2026-12/abc.jpg']);
        $url = '/panel/files/receipt/'.$payment->id;
        $this->get($url)->assertRedirect('/panel/login');
        $this->acting($this->admin('accountant'))->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $reseller = app(ResellerService::class)->create($this->user($this->shop));
        $this->acting(Admin::query()->findOrFail($reseller->admin_id))->get($url)->assertNotFound();
    }

    public function test_reports_count_money_correctly(): void
    {
        $product = $this->product(['price' => 100000, 'cost' => 40000]);
        $user = $this->user($this->shop)->load('bot');
        app(WalletService::class)->apply($user, TxType::Deposit, 300000, 'شارژ');
        $orders = app(OrderService::class);
        $orders->pay($orders->buy($user, $product, [])->load('user.bot'));
        $orders->pay($orders->buy($user, $product, [])->load('user.bot'));
        $this->acting()->get('/panel/reports?period=today')->assertInertia(fn ($page) => $page->where('summary.sales', 200000)->where('summary.orders', 2)->where('summary.profit', 120000)->where('previous.sales', 0));
    }
}
