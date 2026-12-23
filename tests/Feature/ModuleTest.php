<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Modules\ModuleCatalog;
use App\Core\Modules\ModuleManager;
use App\Exceptions\ShopException;
use App\Payments\GatewayRegistry;
use App\Vpn\PanelRegistry;
use Composer\Autoload\ClassLoader;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/** بارگذاری ماژول‌ها مثل بسته نصب، که در آن بارگذار Composer کلاس تازه را پیدا نمی‌کند. */
final class ModuleTest extends TestCase
{
    public function test_modules_load_without_composer(): void
    {
        $dir = sys_get_temp_dir().'/modules-'.bin2hex(random_bytes(4));
        $name = 'Sample'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists("{$dir}/sample/src");
        File::put("{$dir}/sample/module.json", (string) json_encode(['id' => 'sample', 'name' => 'نمونه', 'version' => '1.0.0', 'namespace' => "Modules\\{$name}\\"]));
        File::put("{$dir}/sample/src/Hello.php", "<?php\nnamespace Modules\\{$name};\nfinal class Hello { public const TEXT = 'سلام'; }\n");
        $loader = collect(ClassLoader::getRegisteredLoaders())->first();
        $this->assertNotNull($loader);
        $before = $loader->isClassMapAuthoritative();
        try {
            $loader->setClassMapAuthoritative(true);
            $modules = new ModuleManager($this->app, $dir, $dir.'/state.json');
            $modules->register();
            $this->assertTrue(class_exists("Modules\\{$name}\\Hello"));
            $this->assertSame([], $modules->failures);
        } finally {
            $loader->setClassMapAuthoritative($before);
            File::deleteDirectory($dir);
        }
    }

    public function test_broken_module_is_reported_but_does_not_stop_the_system(): void
    {
        $dir = sys_get_temp_dir().'/modules-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists("{$dir}/bad/src");
        File::put("{$dir}/bad/module.json", (string) json_encode(['id' => 'bad', 'name' => 'خراب', 'version' => '1.0.0', 'namespace' => 'Modules\\NoSuchThing\\', 'gateways' => ['Modules\\NoSuchThing\\Pay']]));
        $modules = new ModuleManager($this->app, $dir, $dir.'/state.json');
        $modules->register();
        File::deleteDirectory($dir);
        $this->assertArrayHasKey('bad', $modules->failures);
    }

    public function test_every_bundled_module_is_complete(): void
    {
        $this->assertSame([], app(ModuleManager::class)->failures);
        $this->assertGreaterThanOrEqual(32, count(app(GatewayRegistry::class)->all()));
        $this->assertGreaterThanOrEqual(16, count(app(PanelRegistry::class)->all()));
        $this->assertSame(0, Artisan::call('panel:doctor', ['--package' => true]));
    }

    /** @return array{0:ModuleManager, 1:string} */
    private function sandbox(): array
    {
        $dir = sys_get_temp_dir().'/modules-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($dir.'/modules');

        return [new ModuleManager($this->app, $dir.'/modules', $dir.'/state.json'), $dir];
    }

    /** @param array<string,mixed> $more */
    private function zip(string $dir, string $id, string $version, array $more = []): string
    {
        $zip = new ZipArchive;
        $zip->open($path = $dir."/{$id}-{$version}.zip", ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('module.json', (string) json_encode(['id' => $id, 'name' => 'ماژول '.$id, 'version' => $version, 'namespace' => 'Modules\\Shop'.ucfirst($id).'\\', 'author' => 'تست', ...$more]));
        $zip->addFromString('src/Any.php', "<?php\n");
        $zip->close();

        return $path;
    }

    public function test_official_module_is_installed_and_updated_only_when_the_file_is_genuine(): void
    {
        [$modules, $dir] = $this->sandbox();
        $file = $this->zip($dir, 'coupons', '1.0.0');
        $row = ['id' => 'coupons', 'name' => 'کوپن', 'version' => '1.0.0', 'zip' => 'https://files.test/coupons.zip', 'sha256' => hash_file('sha256', $file), 'core' => '>=1.0.0'];
        $index = [$row, ['id' => 'future', 'version' => '9.0.0', 'core' => '>=99.0.0'] + $row, ['id' => 'broken', 'zip' => 'http://insecure.test/x.zip'] + $row];
        Http::fake(['github.com/*' => function () use (&$index) {
            return Http::response(['modules' => $index]);
        }, 'files.test/*' => function () use (&$file) {
            return Http::response((string) file_get_contents($file));
        }]);
        $catalog = new ModuleCatalog($modules);
        $list = $catalog->list()['items'];
        $this->assertSame([['coupons', true], ['future', false]], array_map(fn (array $m): array => [$m['id'], $m['compatible']], $list), 'آدرس ناامن در فهرست نمی‌آید');
        $this->assertSame('1.0.0', $catalog->install('coupons')->version);
        $this->assertSame(['1.0.0', false], [$catalog->list()['items'][0]['installed'], $catalog->list()['items'][0]['update']]);

        $file = $this->zip($dir, 'coupons', '1.1.0');
        $index[0]['version'] = '1.1.0';
        try {
            $catalog->install('coupons');
            $this->fail('فایلی که checksum آن فرق دارد نباید نصب شود');
        } catch (ShopException $e) {
            $this->assertStringContainsString('سالم نیست', $e->getMessage());
        }
        $this->assertSame('1.0.0', $modules->find('coupons')->version);
        $index[0]['sha256'] = hash_file('sha256', $file);
        $this->assertTrue($catalog->list(true)['items'][0]['update']);
        $this->assertSame('1.1.0', $catalog->install('coupons')->version);
        try {
            $catalog->install('future');
            $this->fail('ماژول ناسازگار نباید نصب شود');
        } catch (ShopException) {
            $this->addToAssertionCount(1);
        }
        File::deleteDirectory($dir);
    }

    public function test_paid_module_works_only_with_a_valid_license(): void
    {
        [$modules, $dir] = $this->sandbox();
        config(['app.url' => 'https://shop.test']);
        $answer = ['valid' => false, 'message' => 'کلید پیدا نشد'];
        $offline = false;
        Http::fake(function (Request $request) use (&$answer, &$offline) {
            $this->assertSame(['paid', 'shop.test'], [$request['module'], $request['domain']]);

            return $offline ? Http::response('', 503) : Http::response($answer);
        });
        $module = $modules->installFromZip($this->zip($dir, 'paid', '1.0.0', ['license' => 'https://license.test/check']));
        $this->assertFalse($modules->isEnabled('paid'), 'ماژول پولی بدون کلید روشن نمی‌شود');
        try {
            $modules->enable('paid');
            $this->fail('بدون لایسنس نباید روشن شود');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('لایسنس', $e->getMessage());
        }
        try {
            $modules->licenses()->activate($module, 'WRONG');
            $this->fail('کلید اشتباه نباید پذیرفته شود');
        } catch (ShopException $e) {
            $this->assertStringContainsString('کلید پیدا نشد', $e->getMessage());
        }
        $answer = ['valid' => true, 'expires_at' => now()->addYear()->toIso8601String()];
        $modules->licenses()->activate($module, 'GOOD-KEY-1234');
        $modules->enable('paid');
        $this->assertTrue($modules->isEnabled('paid'));
        $this->assertSame('••••1234', $modules->licenses()->describe($module)['key']);
        $this->assertStringNotContainsString('GOOD-KEY', (string) file_get_contents($dir.'/module-licenses.json'));

        $offline = true;
        $this->assertSame([], $modules->recheckLicenses(), 'خرابی سرور سازنده ماژول را فوری خاموش نمی‌کند');
        $offline = false;
        $answer = ['valid' => false, 'message' => 'باطل شد'];
        $this->assertSame(['ماژول paid'], $modules->recheckLicenses());
        $this->assertFalse($modules->isEnabled('paid'));
        File::deleteDirectory($dir);
    }
}
