<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Exceptions\ShopException;
use App\Models\Admin;
use App\Models\Bot;
use App\Models\BotButton;
use App\Services\System\EnvFile;
use App\Services\System\Installer;
use Dotenv\Dotenv;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** نصب‌کننده وب: قفل مرورگر، مراحل نصب، پیام خطاها و بسته شدن بعد از پایان. */
final class InstallerTest extends TestCase
{
    private string $dir;

    private string $database = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/install-'.bin2hex(random_bytes(5));
        File::ensureDirectoryExists($this->dir);
        File::copy(base_path('.env.example'), $this->dir.'/.env.example');
        config(['platform.installed' => false, 'platform.installed_lock' => $this->dir.'/installed.lock']);
        $this->app->useStoragePath($this->storage());
        $this->app->bind(EnvFile::class, fn (): EnvFile => new EnvFile($this->dir.'/.env'));
    }

    protected function tearDown(): void
    {
        if ($this->database !== '') {
            DB::connection('mysql')->statement("drop database if exists `{$this->database}`");
        }
        parent::tearDown();
        (new Filesystem)->deleteDirectory($this->dir);
    }

    /**
     * دیتابیس تازه و خالی، مثل نصب واقعی؛ روی MySQL خود نصب‌کننده آن را می‌سازد.
     *
     * @return array<string,mixed>
     */
    private function emptyDatabase(): array
    {
        DB::rollBack(); // نصب‌کننده اتصال را عوض می‌کند؛ تراکنش خود تست باید پیش از آن بسته شود
        if (config('database.default') === 'mysql') {
            $db = config('database.connections.mysql');
            $this->database = 'install_test_'.bin2hex(random_bytes(3));

            return ['host' => $db['host'], 'port' => $db['port'], 'database' => $this->database, 'username' => $db['username'], 'password' => $db['password']];
        }
        touch($this->dir.'/shop.sqlite');

        return ['driver' => 'sqlite', 'database' => $this->dir.'/shop.sqlite'];
    }

    private function storage(): string
    {
        foreach (['app', 'framework/views', 'framework/cache/data', 'logs'] as $folder) {
            File::ensureDirectoryExists($this->dir.'/storage/'.$folder);
        }

        return $this->dir.'/storage';
    }

    /** مرورگری که صفحه نصب را اول باز کرده است؛ خروجی توکن آن است. */
    private function open(): string
    {
        $response = $this->get('/install')->assertOk();
        $cookie = collect($response->headers->getCookies())->first(fn ($c): bool => $c->getName() === 'install_token');
        $this->assertNotNull($cookie, 'توکن نصب به مرورگر داده نشد');
        $this->assertTrue($cookie->isHttpOnly());

        return (string) $cookie->getValue();
    }

    /** @param array<string,mixed> $data */
    private function step(string $token, string $path, array $data = []): TestResponse
    {
        return $this->withCredentials()->withUnencryptedCookie('install_token', $token)->postJson('/install/'.$path, $data, ['X-Install-Token' => $token]);
    }

    public function test_every_page_goes_to_the_installer_until_it_is_done(): void
    {
        $this->get('/panel/login')->assertRedirect('/install');
        $this->getJson('/api/v1/me')->assertStatus(503)->assertJsonPath('error', 'not_installed');
        $this->get('/install/ping')->assertOk()->assertSeeText('pong');
        config(['platform.installed' => true]);
        $this->get('/panel/login')->assertOk();
        $this->get('/install')->assertRedirect('/');
        $this->postJson('/install/run/tables')->assertNotFound();
    }

    public function test_only_the_first_browser_can_install(): void
    {
        $token = $this->open();
        $this->flushHeaders();
        // مرورگر دوم صفحه قفل را می‌بیند و توکن نمی‌گیرد
        $second = $this->get('/install')->assertOk();
        $this->assertStringContainsString('"token":""', (string) $second->getContent());
        $this->postJson('/install/run/tables')->assertForbidden();
        $this->postJson('/install/run/tables', [], ['X-Install-Token' => 'wrong'])->assertForbidden();
        // کوکی بدون سرآیند، یعنی درخواست از سایت دیگر
        $this->withCredentials()->withUnencryptedCookie('install_token', $token)->postJson('/install/run/tables')->assertForbidden();
        $this->step($token, 'run/tables')->assertOk();
        // توکن خام روی دیسک نیست
        $this->assertStringNotContainsString($token, (string) file_get_contents(storage_path('app/install.token')));
    }

    public function test_full_installation(): void
    {
        $this->telegram->respond('getMe', fn (): array => ['ok' => true, 'result' => ['id' => 1234567890, 'username' => 'fresh_bot', 'first_name' => 'تازه']]);
        $token = $this->open();
        $botToken = '1234567890:'.str_repeat('A', 35);
        $this->step($token, 'bot', ['token' => $botToken])->assertOk()->assertJsonPath('username', 'fresh_bot');
        $this->step($token, 'run/env', ['db' => $this->emptyDatabase(), 'proxy' => "http://u:p'a\"s \$1#@h:1", 'url' => 'https://Shop.Test/', 'brand' => 'وی‌پی‌ان آسان', 'panel_path' => 'manage', 'worker' => 'supervisor'])->assertOk();
        $env = (string) file_get_contents($this->dir.'/.env');
        foreach (['APP_URL=https://shop.test', 'PANEL_PATH=manage', 'QUEUE_WORKER=supervisor', 'TELEGRAM_PROCESSING=queue', 'APP_DEBUG=false', 'SESSION_SECURE_COOKIE=true'] as $line) {
            $this->assertStringContainsString($line."\n", $env);
        }
        $this->assertMatchesRegularExpression('/^APP_KEY=base64:\S{44}$/m', $env);
        $this->assertSame("http://u:p'a\"s \$1#@h:1", Dotenv::parse($env)['TELEGRAM_PROXY'], 'مقدار با نویسه‌های خاص باید سالم خوانده شود');
        $this->assertSame('0600', substr(sprintf('%o', fileperms($this->dir.'/.env')), -4));

        do {
            $answer = $this->step($token, 'run/tables')->assertOk();
        } while ($answer->json('again'));
        $this->assertTrue(Schema::hasTable('webhook_deliveries'));
        $this->step($token, 'run/finish')->assertUnprocessable();
        $this->step($token, 'run/data', ['brand' => 'وی‌پی‌ان آسان'])->assertOk();
        $this->assertGreaterThan(5, BotButton::query()->count());
        $this->assertSame('وی‌پی‌ان آسان', setting('general.brand'));
        $this->step($token, 'run/admin', ['name' => 'سارا', 'email' => ' Sara@Shop.test ', 'password' => 'a-long-password', 'telegram_id' => '۱۲۳۴۵۶'])->assertOk();
        $admin = Admin::query()->sole();
        $this->assertSame(['sara@shop.test', 123456, 'super'], [$admin->email, $admin->telegram_id, $admin->role?->slug]);
        $this->assertTrue(Hash::check('a-long-password', $admin->password));
        $this->step($token, 'run/bot', ['token' => $botToken, 'brand' => 'وی‌پی‌ان آسان'])->assertOk()->assertJsonMissing(['warning' => true]);
        $this->assertNotNull(Bot::query()->sole()->webhook_set_at);
        $this->step($token, 'run/finish')->assertOk()->assertJsonPath('bot', 'fresh_bot')->assertJsonStructure(['panel', 'cron', 'web_cron', 'php']);
        $this->assertFileExists($this->dir.'/installed.lock');

        // بعد از پایان، هیچ مرحله‌ای دوباره اجرا نمی‌شود؛ فقط صاحب نصب وضعیت کران را می‌بیند
        $this->step($token, 'run/admin', ['email' => 'hacker', 'password' => 'a-long-password'])->assertNotFound();
        $this->assertSame(1, Admin::query()->count());
        $this->withCredentials()->withUnencryptedCookie('install_token', $token)->getJson('/install/status', ['X-Install-Token' => $token])->assertOk()->assertJsonPath('cron', false);
    }

    public function test_bot_problems_do_not_stop_the_installation(): void
    {
        $token = $this->open();
        $this->step($token, 'bot', ['token' => 'bad'])->assertUnprocessable();
        $this->telegram->respond('getMe', fn (): array => ['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized']);
        $answer = $this->step($token, 'bot', ['token' => '1234567890:'.str_repeat('A', 35)]);
        $this->assertStringContainsString('قبول نکرد', (string) $answer->assertUnprocessable()->json('message'));
        $this->telegram->respond('getMe', fn (): array => ['ok' => true, 'result' => ['id' => 1234567890, 'username' => 'fresh_bot', 'first_name' => 'تازه']]);
        $this->telegram->respond('setWebhook', fn (): array => ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: bad webhook']);
        $this->step($token, 'run/bot', ['token' => '1234567890:'.str_repeat('A', 35)])->assertOk()->assertJsonPath('warning', true);
        $this->assertSame(1, Bot::query()->count());
        $this->step($token, 'run/bot')->assertOk()->assertJsonPath('skipped', true);
    }

    /** @return array<string, array{0:array<string,mixed>, 1:string}> */
    public static function badInputs(): array
    {
        $good = ['db' => ['driver' => 'sqlite', 'database' => ':memory:'], 'url' => 'https://shop.test', 'panel_path' => 'panel'];

        return [
            'آدرس با مسیر' => [[...$good, 'url' => 'https://shop.test/vpn'], 'آدرس سایت'], 'آدرس خراب' => [[...$good, 'url' => 'https://bad host'], 'آدرس سایت'], 'مسیر رزروشده' => [[...$good, 'panel_path' => 'api'], 'مسیر پنل'], 'مسیر فارسی' => [[...$good, 'panel_path' => 'پنل'], 'مسیر پنل'],
            'کلید خراب' => [[...$good, 'app_key' => 'base64:AAAA'], 'APP_KEY'], 'نام دیتابیس خراب' => [[...$good, 'db' => ['database' => 'x`; drop']], 'نام دیتابیس'],
        ];
    }

    /** @param array<string,mixed> $input */
    #[DataProvider('badInputs')]
    public function test_wrong_inputs_are_explained(array $input, string $message): void
    {
        $this->assertStringContainsString($message, (string) $this->step($this->open(), 'run/env', $input)->assertUnprocessable()->json('message'));
        $this->assertFileDoesNotExist($this->dir.'/.env');
    }

    public function test_admin_inputs_are_checked(): void
    {
        $token = $this->open();
        $this->step($token, 'run/data');
        foreach ([['email' => 'ab', 'password' => 'a-long-password'], ['email' => 'a b c', 'password' => 'a-long-password'], ['email' => 'admin', 'password' => 'short'], ['email' => 'admin', 'password' => 'a-long-password', 'telegram_id' => '@ali']] as $input) {
            $this->step($token, 'run/admin', $input)->assertUnprocessable();
        }
        $this->assertSame(0, Admin::query()->count());
    }

    public function test_previous_key_is_kept_so_old_data_stays_readable(): void
    {
        $token = $this->open();
        $old = (string) config('app.key');
        $input = ['db' => $this->emptyDatabase(), 'url' => 'https://shop.test', 'panel_path' => 'panel'];
        $this->step($token, 'run/env', $input)->assertOk();
        $this->assertStringContainsString("APP_KEY={$old}\n", (string) file_get_contents($this->dir.'/.env'));
        $other = 'base64:'.base64_encode(random_bytes(32));
        $this->step($token, 'run/env', [...$input, 'app_key' => $other])->assertOk();
        $this->assertStringContainsString("APP_KEY={$other}\n", (string) file_get_contents($this->dir.'/.env'));
    }

    public function test_domain_check_explains_ssl_problems(): void
    {
        $installer = app(Installer::class);
        $this->assertSame('error', $installer->site('http://shop.test')['status']);
        Http::fake(['good.test/*' => Http::response('pong'), 'other.test/*' => Http::response('hello', 404), 'badssl.test/*' => fn () => throw new ConnectionException('cURL error 60: SSL certificate problem'), 'closed.test/*' => fn () => throw new ConnectionException('cURL error 7: Failed to connect')]);
        $this->assertSame(['ok', 'warning', 'error', 'warning'], array_map(fn (string $h): string => $installer->site('https://'.$h)['status'], ['good.test', 'other.test', 'badssl.test', 'closed.test']));
    }

    public function test_database_is_checked_with_the_real_server(): void
    {
        if (config('database.default') !== 'mysql') {
            $this->markTestSkipped('فقط روی MySQL یا MariaDB.');
        }
        $db = config('database.connections.mysql');
        $good = ['host' => $db['host'], 'port' => $db['port'], 'database' => $db['database'], 'username' => $db['username'], 'password' => $db['password']];
        $installer = app(Installer::class);
        $info = $installer->database($good);
        $this->assertTrue($info['ours']);
        $this->assertGreaterThan(40, $info['tables']);
        $this->assertMatchesRegularExpression('/^(8|9|1\d)\.\d+/', $info['version']);
        $fresh = 'install_test_'.bin2hex(random_bytes(3));
        try {
            $this->assertSame(0, $installer->database([...$good, 'database' => $fresh])['tables'], 'اگر کاربر اجازه دارد، دیتابیس ساخته می‌شود');
        } finally {
            DB::connection('install')->statement("drop database if exists `{$fresh}`");
        }
        $this->expectException(ShopException::class);
        $this->expectExceptionMessage('وصل نشد');
        $installer->database([...$good, 'port' => 1]);
    }

    public function test_web_cron_needs_its_secret_address(): void
    {
        config(['platform.installed' => true]);
        // خود زمان‌بند اجرا نمی‌شود؛ کارهای پس‌زمینه‌اش پردازه جدا هستند و بیرون از تراکنش تست در دیتابیس می‌نویسند
        Artisan::shouldReceive('call')->once()->with('schedule:run')->andReturn(0);
        $this->get('/hooks/cron/'.str_repeat('a', 40))->assertNotFound();
        $this->get('/hooks/cron/'.Installer::cronToken())->assertOk()->assertSeeText('ok');
    }
}
