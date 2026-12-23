<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Core\Modules\ModuleManager;
use App\Payments\GatewayRegistry;
use App\Vpn\PanelRegistry;
use Composer\Autoload\ClassLoader;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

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
}
