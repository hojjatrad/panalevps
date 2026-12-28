<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Admin;
use App\Services\Resellers\ResellerService;
use App\Telegram\Handlers\ResellerHandler;
use Tests\TestCase;

/** نماینده فقط با نام کاربری و رمز خودش وارد پنل می‌شود؛ لینک یک‌بارمصرف تلگرام برای او باز نمی‌شود. */
final class ResellerPanelLoginTest extends TestCase
{
    protected function resellerWithLogin(): array
    {
        $bot = $this->bot();
        $user = $this->user($bot);
        $reseller = app(ResellerService::class)->create($user);
        $login = app(ResellerService::class)->panelPassword($reseller);

        return [$reseller, $login];
    }

    public function test_reseller_logs_in_with_his_own_login_and_password(): void
    {
        [, $login] = $this->resellerWithLogin();

        $this->post(route('panel.login'), ['email' => $login['login'], 'password' => $login['password']])
            ->assertSessionHasNoErrors();
    }

    public function test_wrong_password_is_refused(): void
    {
        [, $login] = $this->resellerWithLogin();

        $this->post(route('panel.login'), ['email' => $login['login'], 'password' => 'wrong-password'])
            ->assertSessionHasErrors('email');
    }

    public function test_new_password_replaces_the_old_one(): void
    {
        [$reseller, $old] = $this->resellerWithLogin();
        $new = app(ResellerService::class)->panelPassword($reseller);

        $this->post(route('panel.login'), ['email' => $old['login'], 'password' => $old['password']])->assertSessionHasErrors('email');
        $this->assertSame($old['login'], $new['login']);
        $this->post(route('panel.login'), ['email' => $new['login'], 'password' => $new['password']])->assertSessionHasNoErrors();
    }

    public function test_telegram_one_time_link_is_refused_for_resellers(): void
    {
        [$reseller] = $this->resellerWithLogin();
        $admin = Admin::query()->findOrFail($reseller->admin_id);

        $path = (string) str_replace('https://shop.test', '', ResellerHandler::loginUrl($admin->id));
        $this->get($path)->assertRedirect('/panel/login');
        $this->assertGuest('admin');
    }
}
