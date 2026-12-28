<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ServiceStatus;
use App\Models\AppAccount;
use App\Models\Service;
use App\Services\Vpn\CredentialService;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** حساب نرم‌افزار سرویس SHADORA باید همان نام کاربری و رمز پنل باشد؛ بقیه پنل‌ها رمز جدا دارند. */
final class CredentialMirrorTest extends TestCase
{
    private function service(string $driver, array $secrets): Service
    {
        $server = $this->server(['name' => 'شادورا', 'driver' => $driver]);
        $user = $this->user();

        return Service::query()->create([
            'bot_id' => $user->bot_id, 'user_id' => $user->id, 'server_id' => $server->id, 'name' => 'تست',
            'panel_username' => 'u77_abc', 'volume_bytes' => 0, 'days' => 30, 'status' => ServiceStatus::Active,
            'is_active' => true, 'secrets' => $secrets,
        ]);
    }

    public function test_shadora_login_is_the_panel_login(): void
    {
        $service = $this->service('shadora', ['password' => 'Pass1']);
        $account = app(CredentialService::class)->ensure($service);

        $this->assertSame('u77_abc', $account->username);
        $this->assertTrue(Hash::check('Pass1', $account->password));
        $this->assertSame('Pass1', app(CredentialService::class)->reveal($account));
    }

    public function test_password_change_on_panel_is_followed_on_sync(): void
    {
        $service = $this->service('shadora', ['password' => 'Pass1']);
        $credentials = app(CredentialService::class);
        $credentials->ensure($service);

        $service->secrets = ['password' => 'Pass2'];
        $credentials->mirror($service);

        $account = AppAccount::query()->where('service_id', $service->id)->sole();
        $this->assertSame('u77_abc', $account->username);
        $this->assertTrue(Hash::check('Pass2', $account->password));
    }

    public function test_other_panels_keep_their_own_login(): void
    {
        $service = $this->service('fake', ['password' => 'Pass1']);
        $account = app(CredentialService::class)->ensure($service);

        $this->assertNotSame('u77_abc', $account->username);
    }
}
