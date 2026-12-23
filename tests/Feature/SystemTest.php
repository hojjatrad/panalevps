<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\ServiceStatus;
use App\Enums\TxType;
use App\Exceptions\ShopException;
use App\Jobs\FulfilOrder;
use App\Models\Admin;
use App\Models\Backup;
use App\Models\Bot;
use App\Models\BotButton;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\Service;
use App\Models\SystemUpdate;
use App\Models\User;
use App\Panel\Exchange;
use App\Panel\ResourceManager;
use App\Providers\AppServiceProvider;
use App\Services\Notify\ReminderService;
use App\Services\Orders\OrderService;
use App\Services\System\BackupService;
use App\Services\System\EnvFile;
use App\Services\System\HealthService;
use App\Services\System\MaintenanceService;
use App\Services\System\UpdateService;
use App\Services\Vpn\RenewalService;
use App\Services\WalletService;
use App\Vpn\PanelException;
use Database\Seeders\DatabaseSeeder;
use Dotenv\Dotenv;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use phpseclib3\Crypt\EC;
use Tests\BotTestCase;
use Tests\Support\FakePanel;
use ZipArchive;

/** کارهای دوره‌ای، بکاپ، به‌روزرسانی و ورود و خروج اکسل. */
final class SystemTest extends BotTestCase
{
    private function customer(int $balance = 0): User
    {
        $user = $this->user($this->shop, ['telegram_id' => random_int(1000, 9999999)])->load('bot');
        $balance > 0 && app(WalletService::class)->apply($user, TxType::Deposit, $balance, 'شارژ');

        return $user;
    }

    private function service(User $user): Service
    {
        $orders = app(OrderService::class);
        $orders->pay($orders->buy($user, Product::query()->first() ?? $this->product(), [])->load('user.bot'));

        return Service::query()->where('user_id', $user->id)->latest('id')->firstOrFail();
    }

    private function inbox(User $user): string
    {
        return strip_tags(implode("\n", array_column($this->sim->chats[(string) $user->telegram_id] ?? [], 'text')));
    }

    public function test_reminders_are_sent_once_and_respect_the_users_choice(): void
    {
        $user = $this->customer(1000000);
        $service = $this->service($user);
        $reminders = app(ReminderService::class);
        $this->assertSame(0, $reminders->services());
        $service->update(['used_bytes' => (int) (30 * 1024 ** 3 * .85)]);
        $this->assertSame(1, $reminders->services());
        $this->assertSame(0, $reminders->services());
        $this->assertStringContainsString('۸۵٪ حجم سرویس', $this->inbox($user));
        $service->update(['expires_at' => now()->addDays(2)]);
        $this->assertSame(1, $reminders->services());
        $this->assertStringContainsString('تا پایان سرویس', $this->inbox($user));
        $service->update(['expires_at' => now()->addHours(5)]);
        $this->assertSame(1, $reminders->services(), 'روز آخر یک بار دیگر یادآوری می‌شود');
        $quiet = $this->customer(1000000);
        $other = $this->service($quiet);
        $quiet->update(['notify' => ['volume' => false, 'expiry' => false]]);
        $other->update(['used_bytes' => 30 * 1024 ** 3 - 5, 'expires_at' => now()->addDay()]);
        $this->assertSame(0, $reminders->services());
        $this->assertSame([], $this->sim->violations);
    }

    public function test_abandoned_cart_is_reminded_once(): void
    {
        $user = $this->customer();
        $order = app(OrderService::class)->buy($user, $this->product(), []);
        $this->assertSame(0, app(ReminderService::class)->abandoned());
        $this->travel(35)->minutes();
        $this->assertSame(1, app(ReminderService::class)->abandoned());
        $this->assertSame(0, app(ReminderService::class)->abandoned());
        $this->assertStringContainsString('منتظر پرداخت شماست', $this->inbox($user));
        // دکمه «ادامه خرید» همان فاکتور را باز می‌کند
        $chatter = $this->chatter('علی', $this->shop, $user->telegram_id);
        $chatter->tap('ادامه خرید')->see('فاکتور', $order->code);
    }

    public function test_auto_renew_pays_from_the_wallet_or_explains_why_not(): void
    {
        $user = $this->customer(250000);
        $service = $this->service($user);
        $service->update(['auto_renew' => true]);
        $this->assertSame(0, app(RenewalService::class)->run(), 'هنوز زود است');
        $service->update(['expires_at' => now()->addHours(10)]);
        $this->assertSame(1, app(RenewalService::class)->run());
        $this->assertSame(50000, $user->refresh()->balance);
        $this->assertTrue($service->refresh()->expires_at->gt(now()->addDays(25)));
        $this->assertStringContainsString('خودکار تمدید شد', $this->inbox($user));
        $service->update(['expires_at' => now()->addHours(10), 'meta' => [...$service->meta, 'auto_try' => 0]]);
        $this->assertSame(0, app(RenewalService::class)->run());
        $this->assertSame(0, app(RenewalService::class)->run());
        $this->assertSame(50000, $user->refresh()->balance);
        $this->assertSame(1, substr_count($this->inbox($user), 'تمدید خودکار'.' ۳۰ گیگ یک‌ماهه انجام نشد'));
        $this->assertSame(0, Order::query()->where('status', OrderStatus::Pending)->count());
    }

    public function test_stuck_order_is_recovered_without_a_second_service(): void
    {
        $user = $this->customer(100000);
        $product = $this->product();
        $server = $product->servers()->firstOrFail();
        FakePanel::$loseResponse[$server->id] = true;
        $orders = app(OrderService::class);
        $order = $orders->buy($user, $product, []);
        // کارگر صف وسط ساخت سرویس کشته شده است
        Queue::fake();
        $orders->pay($order->load('user.bot'));
        $order->refresh()->forceFill(['status' => OrderStatus::Processing, 'updated_at' => now()->subMinutes(20)])->saveQuietly();
        $this->assertSame(1, app(MaintenanceService::class)->recoverOrders());
        Queue::assertPushed(FulfilOrder::class);
        try {
            $orders->fulfil($order);
        } catch (PanelException) {
            // کاربر ساخته شده ولی پاسخ پنل نرسیده؛ تلاش بعدی همان را پیدا می‌کند
        }
        $orders->fulfil($order->refresh());
        $this->assertSame(OrderStatus::Completed, $order->refresh()->status);
        $this->assertSame(1, FakePanel::$creates);
        $this->assertSame(1, Service::query()->where('status', ServiceStatus::Active)->count());
    }

    public function test_long_expired_services_are_removed_from_the_panel(): void
    {
        $this->settings(['services.delete_after' => 7]);
        $service = $this->service($this->customer(100000));
        $service->update(['status' => 'expired', 'expires_at' => now()->subDays(3)]);
        $service->forceFill(['updated_at' => now()->subDays(3)])->saveQuietly();
        $this->assertSame(0, app(MaintenanceService::class)->cleanup());
        $service->forceFill(['expires_at' => now()->subDays(9), 'updated_at' => now()->subDays(9)])->saveQuietly();
        $this->assertSame(1, app(MaintenanceService::class)->cleanup());
        $this->assertSame([], FakePanel::$users[$service->server_id]);
    }

    public function test_every_scheduled_task_runs(): void
    {
        $this->server();
        Http::fake(['*' => Http::response([])]);
        foreach (['pulse', 'payments', 'recover', 'broadcasts', 'servers', 'usage', 'reminders', 'renew', 'rates', 'tiers', 'cleanup'] as $task) {
            $this->artisan('panel:run', ['task' => $task])->assertSuccessful();
        }
        $this->artisan('panel:run', ['task' => 'nope'])->assertExitCode(2);
        $checks = collect(app(HealthService::class)->checks())->keyBy('key');
        $this->assertSame('ok', $checks['cron']['status']);
        $this->assertSame('ok', $checks['db']['status']);
        $this->assertNotSame([], app(HealthService::class)->info());
    }

    public function test_admin_command_restores_access(): void
    {
        $this->artisan('panel:admin', ['email' => 'Boss@Shop.test', '--password' => 'LongPass123'])->assertSuccessful();
        $admin = Admin::query()->where('email', 'boss@shop.test')->sole();
        $this->assertTrue($admin->isSuper());
        $admin->forceFill(['two_factor_at' => now(), 'two_factor_secret' => 'X', 'is_active' => false])->save();
        $this->artisan('panel:admin', ['email' => 'boss@shop.test', '--password' => 'Another1234'])->assertSuccessful();
        $admin->refresh();
        $this->assertTrue($admin->is_active && $admin->two_factor_at === null && password_verify('Another1234', $admin->password));
        $this->artisan('panel:admin', ['email' => 'x@y.z', '--password' => 'short'])->assertFailed();
    }

    private function needZip(): void
    {
        if (! class_exists(ZipArchive::class)) {
            $this->markTestSkipped('این PHP افزونه zip ندارد؛ با /tmp/t.sh lite اجرا می‌شود.');
        }
    }

    public function test_backup_restores_everything_even_with_another_key(): void
    {
        $this->needZip();
        $env = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($env, "APP_NAME=x\nAPP_KEY=old\n");
        $this->app->instance(EnvFile::class, new EnvFile($env));
        $user = $this->customer(777000);
        $service = $this->service($user);
        $token = (string) $this->shop->token;
        $links = $service->links;
        $backups = app(BackupService::class);
        $this->settings(['backup.password' => 'zip-pass']);
        $backup = $backups->create();
        $path = $backups->path($backup);
        $zip = new ZipArchive;
        $zip->open($path);
        $this->assertFalse($zip->getFromName('manifest.json'), 'محتوای بکاپ بدون رمز خوانده نمی‌شود');
        $zip->close();

        // سرور تازه با کلید دیگر و داده دیگر
        $copy = sys_get_temp_dir().'/restore-test.zip';
        copy($path, $copy);
        $old = (string) config('app.key');
        User::query()->whereKey($user->id)->update(['balance' => 0]);
        Service::query()->delete();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstances();
        Model::encryptUsing(null);
        foreach (['غلط' => 'رمز بکاپ درست نیست', '' => 'رمز دارد'] as $password => $message) {
            try {
                $backups->restore($copy, (string) $password, false);
                $this->fail();
            } catch (ShopException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
        $backups->restore($copy, 'zip-pass', false);
        Crypt::clearResolvedInstances();
        $this->assertSame(777000 - 100000, User::query()->findOrFail($user->id)->balance);
        $this->assertSame($links, Service::query()->findOrFail($service->id)->links);
        $this->assertSame($token, (string) Bot::query()->findOrFail($this->shop->id)->token);
        $this->assertStringContainsString('APP_PREVIOUS_KEYS='.$old, (string) file_get_contents($env));
        File::delete([$copy, $path, $env]);
    }

    public function test_damaged_backup_changes_nothing(): void
    {
        $this->needZip();
        $user = $this->customer(5000);
        $backups = app(BackupService::class);
        $backup = $backups->create('manual', '');
        $path = $backups->path($backup);
        $zip = new ZipArchive;
        $zip->open($path);
        $rows = explode("\n", (string) $zip->getFromName('tables/users.ndjson'));
        array_shift($rows);
        $zip->addFromString('tables/users.ndjson', implode("\n", $rows));
        $zip->close();
        try {
            $backups->restore($path, '', false);
            $this->fail();
        } catch (ShopException $e) {
            $this->assertStringContainsString('ناقص', $e->getMessage());
        }
        $this->assertSame(5000, User::query()->findOrFail($user->id)->balance);
        $zip->open($path);
        $zip->addFromString('files/uploads/../../../evil.php', '<?php');
        $zip->close();
        $this->expectException(ShopException::class);
        $this->expectExceptionMessage('ناامن');
        $backups->restore($path, '', false);
    }

    public function test_scheduled_backup_goes_to_telegram_only_with_a_password(): void
    {
        $this->needZip();
        $boss = $this->chatter('مدیر')->start();
        $this->admin('super', $boss->id);
        $this->settings(['backup.chat' => '-100777', 'backup.hours' => 24, 'backup.keep' => 2]);
        $backups = app(BackupService::class);
        $this->assertNotNull($backups->scheduled());
        $this->assertArrayNotHasKey('-100777', $this->sim->chats);
        $this->assertStringContainsString('رمز بگذارید', $boss->history());
        $this->assertNull($backups->scheduled(), 'هنوز ۲۴ ساعت نگذشته');
        $this->settings(['backup.password' => 'p@ss']);
        for ($i = 0; $i < 3; $i++) {
            $this->travel(25)->hours();
            $this->assertNotNull($backups->scheduled());
        }
        $this->assertCount(3, $this->sim->chats['-100777']);
        $this->assertSame(2, Backup::query()->where('type', 'auto')->count());
        Backup::query()->get()->each(fn (Backup $b) => $backups->remove($b));
    }

    public function test_update_checks_version_signature_and_package(): void
    {
        config(['platform.update.repository' => 'x/y']);
        $release = fn (string $tag, bool $pre = false): array => ['tag_name' => $tag, 'prerelease' => $pre, 'draft' => false, 'body' => 'تغییرها', 'html_url' => 'https://github.com/x/y', 'published_at' => '2026-12-01T00:00:00Z', 'assets' => [['name' => 'panalevps-woocommerce-1.2.0.zip', 'browser_download_url' => 'https://github.com/x/y/woo.zip'], ['name' => 'panalevps-1.2.0.zip', 'browser_download_url' => 'https://github.com/x/y/p.zip'], ['name' => 'panalevps-1.2.0.zip.sha256', 'browser_download_url' => 'https://github.com/x/y/p.zip.sha256']]];
        Http::fake(['api.github.com/*' => Http::response([$release('v9.0.0-beta', true), $release('v1.2.0'), $release('v1.0.0')]), '*.sha256' => Http::response(str_repeat('0', 64)), '*.zip' => Http::response(str_repeat('x', 5000))]);
        $updates = app(UpdateService::class);
        $this->assertSame(['1.2.0', true], [$updates->check(true)['latest'], $updates->check()['available']]);
        $this->assertSame('https://github.com/x/y/p.zip', $updates->check()['asset'], 'افزونه وردپرس با بسته برنامه اشتباه گرفته نمی‌شود');
        config(['platform.update.channel' => 'beta']);
        $this->assertSame('9.0.0-beta', $updates->check(true)['latest']);
        config(['platform.update.channel' => 'stable']);
        try {
            $updates->install();
            $this->fail();
        } catch (ShopException $e) {
            $this->assertStringContainsString('checksum', $e->getMessage());
        }
        $this->assertSame(0, SystemUpdate::query()->count());
        $pair = EC::createKey('Ed25519');
        $public = base64_encode(substr((string) base64_decode((string) preg_replace('/-----[^-]+-----|\s/', '', $pair->getPublicKey()->toString('PKCS8'))), -32));
        $this->assertTrue(UpdateService::signed('hash', $pair->sign('hash'), $public));
        $this->assertFalse(UpdateService::signed('other', $pair->sign('hash'), $public));
    }

    public function test_update_package_must_be_complete(): void
    {
        $this->needZip();
        $path = sys_get_temp_dir().'/bad-update.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('readme.txt', 'x');
        $zip->close();
        $version = (string) file_get_contents(base_path('VERSION'));
        try {
            app(UpdateService::class)->installFromFile($path);
            $this->fail();
        } catch (ShopException $e) {
            $this->assertStringContainsString('بسته کامل نصب نیست', $e->getMessage());
        }
        $this->assertSame($version, (string) file_get_contents(base_path('VERSION')));
        $this->assertFalse(app()->isDownForMaintenance());
        File::delete($path);
    }

    public function test_env_file_keeps_other_lines_and_quotes_special_values(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($path, "# توضیح\nAPP_NAME=\"نام من\"\nDB_PASSWORD=\n#REDIS_HOST=1\n");
        (new EnvFile($path))->set(['DB_PASSWORD' => 'a b#$c"d', 'REDIS_HOST' => '127.0.0.1', 'NEW' => true]);
        $values = Dotenv::parse((string) file_get_contents($path));
        $this->assertSame(['نام من', 'a b#$c"d', '127.0.0.1', 'true'], [$values['APP_NAME'], $values['DB_PASSWORD'], $values['REDIS_HOST'], $values['NEW']]);
        (new EnvFile($path))->set(['DB_PASSWORD' => "it's\$1"]);
        $this->assertSame("it's\$1", Dotenv::parse((string) file_get_contents($path))['DB_PASSWORD']);
        $this->assertStringContainsString('# توضیح', (string) file_get_contents($path));
        unlink($path);
    }

    public function test_excel_export_neutralizes_formulas_and_import_validates_rows(): void
    {
        $this->needZip();
        $manager = app(ResourceManager::class);
        $boss = $this->admin();
        $coupons = $manager->open('coupons', $boss, 'edit');
        $csv = "\u{FEFF}کد,نوع,مقدار\nNEW10,percent,۱۰\nNEW20,percent,20\n,percent,5\nNEW99,percent,500\n";
        $path = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, $csv);
        $exchange = app(Exchange::class);
        $labels = array_map(fn ($f): string => $f->label, $coupons->fields(null));
        file_put_contents($path, str_replace(['کد,نوع,مقدار'], [$labels[0].',type,value'], $csv));
        $check = $exchange->import($coupons, $path, 'csv', true);
        $this->assertSame([2, 2, 0], [$check['created'], count($check['errors']), Coupon::query()->count()]);
        $done = $exchange->import($coupons, $path, 'csv', false);
        $this->assertSame([2, 2], [$done['created'], Coupon::query()->count()]);
        // خروجی JSON دوباره قابل ورود است
        ob_start();
        $exchange->export($coupons, [], 'json')->sendContent();
        $json = (string) ob_get_clean();
        $rows = json_decode($json, true);
        $rows[0]['value'] = 33;
        file_put_contents($path, json_encode($rows));
        $this->assertSame(2, $exchange->import($coupons, $path, 'json', false)['updated']);
        $this->assertSame(1, Coupon::query()->where('value', 33)->count());

        $this->user($this->shop, ['first_name' => '=HYPERLINK("http://evil","x")']);
        ob_start();
        $exchange->export($manager->open('users', $boss), [], 'xlsx')->sendContent();
        file_put_contents($path, (string) ob_get_clean());
        $zip = new ZipArchive;
        $zip->open($path);
        $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $this->assertStringNotContainsString('<f>', $sheet);
        unlink($path);
    }

    public function test_seeder_never_overwrites_admin_changes(): void
    {
        BotButton::query()->where('key', 'shop')->sole()->update(['text' => 'فروشگاه من']);
        $this->seed(DatabaseSeeder::class);
        $this->assertSame('فروشگاه من', BotButton::query()->where('key', 'shop')->sole()->text);
        $this->assertSame(12, BotButton::query()->count());
    }

    /** سرآیند X-Forwarded-For فقط از پروکسی مورد اعتماد پذیرفته می‌شود، وگرنه محدودیت آی‌پی پنل دور زده می‌شود. */
    public function test_client_ip_comes_only_from_trusted_proxies(): void
    {
        Route::get('_ip', fn (Request $r) => $r->ip());
        $read = function (?string $proxies): string {
            config(['platform.trusted_proxies' => $proxies]);
            (new AppServiceProvider($this->app))->boot();

            return $this->call('GET', '/_ip', server: ['REMOTE_ADDR' => '10.0.0.9', 'HTTP_X_FORWARDED_FOR' => '5.6.7.8'])->getContent() ?: '';
        };
        $this->assertSame('10.0.0.9', $read(null));
        $this->assertSame('10.0.0.9', $read('192.168.1.1'));
        $this->assertSame('5.6.7.8', $read('10.0.0.9'));
        $this->assertSame('5.6.7.8', $read('10.0.0.0/8, 192.168.1.1'));
        $read(null);
    }
}
