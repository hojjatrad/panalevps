<?php

declare(strict_types=1);

namespace Tests\Feature\Panel;

use App\Core\Support\Totp;
use App\Models\ActivityLog;
use App\Services\Security\PanelAccess;
use App\Telegram\Handlers\ResellerHandler;
use Illuminate\Support\Facades\Auth;
use Tests\PanelTestCase;

final class LoginTest extends PanelTestCase
{
    public function test_guest_is_sent_to_login_and_back_to_the_page_he_wanted(): void
    {
        $this->get('/panel/r/orders')->assertRedirect('/panel/login');
        $this->post('/panel/login', ['email' => strtoupper($this->boss->email), 'password' => 'S3cret!pass'])->assertRedirect('/panel/r/orders');
        $this->assertAuthenticatedAs($this->boss, 'admin');
        $this->assertSame(1, ActivityLog::query()->where('action', 'login')->count());
    }

    public function test_wrong_password_unknown_user_and_disabled_admin_get_the_same_answer(): void
    {
        $off = $this->admin('support', ['is_active' => false]);
        foreach ([[$this->boss->email, 'wrong-pass'], ['nobody@x.test', 'S3cret!pass'], [$off->email, 'S3cret!pass']] as [$email, $password]) {
            $this->from('/panel/login')->post('/panel/login', compact('email', 'password'))->assertSessionHasErrors(['email' => 'نام کاربری یا رمز درست نیست.']);
        }
        $this->assertGuest('admin');
    }

    public function test_login_is_rate_limited(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->post('/panel/login', ['email' => 'a@b.c', 'password' => 'xxxxxxxx']);
        }
        $this->post('/panel/login', ['email' => $this->boss->email, 'password' => 'S3cret!pass'])->assertStatus(429);
    }

    public function test_two_factor_code_works_once_and_recovery_code_works_once(): void
    {
        $secret = Totp::secret();
        $this->boss->forceFill(['two_factor_secret' => $secret, 'two_factor_at' => now()])->save();
        $codes = app(PanelAccess::class)->recoveryCodes($this->boss);
        $enter = fn () => $this->post('/panel/login', ['email' => $this->boss->email, 'password' => 'S3cret!pass'])->assertRedirect('/panel/login/verify');
        $enter();
        $this->assertGuest('admin');
        $this->get('/panel')->assertRedirect('/panel/login');
        $this->post('/panel/login/verify', ['code' => '000000'])->assertSessionHasErrors('code');
        $code = Totp::code($secret);
        $this->post('/panel/login/verify', ['code' => $code])->assertRedirect('/panel');
        $this->assertAuthenticated('admin');

        // همان کد در همان ۳۰ ثانیه دوباره پذیرفته نمی‌شود
        Auth::guard('admin')->logout();
        $enter();
        $this->post('/panel/login/verify', ['code' => $code])->assertSessionHasErrors('code');
        $this->post('/panel/login/verify', ['code' => $codes[0]])->assertRedirect('/panel');
        Auth::guard('admin')->logout();
        $enter();
        $this->post('/panel/login/verify', ['code' => $codes[0]])->assertSessionHasErrors('code');
        $this->assertCount(7, $this->boss->refresh()->two_factor_recovery ?? []);
    }

    public function test_telegram_link_works_once_and_cannot_be_forged(): void
    {
        $path = (string) str_replace('https://shop.test', '', ResellerHandler::loginUrl($this->boss->id));
        $this->get(str_replace('admin='.$this->boss->id, 'admin=999', $path))->assertRedirect('/panel/login');
        $this->assertGuest('admin');
        $this->get($path)->assertRedirect('/panel');
        $this->assertAuthenticated('admin');
        Auth::guard('admin')->logout();
        $this->get($path)->assertRedirect('/panel/login');
        $this->assertGuest('admin');
        $late = (string) str_replace('https://shop.test', '', ResellerHandler::loginUrl($this->boss->id));
        $this->travel(6)->minutes();
        $this->get($late)->assertRedirect('/panel/login');
        $this->assertGuest('admin');
    }

    public function test_telegram_login_still_asks_for_the_second_factor(): void
    {
        $this->boss->forceFill(['two_factor_secret' => Totp::secret(), 'two_factor_at' => now()])->save();
        $this->get((string) str_replace('https://shop.test', '', ResellerHandler::loginUrl($this->boss->id)))->assertRedirect('/panel/login/verify');
        $this->assertGuest('admin');
    }

    public function test_ip_lists(): void
    {
        $this->settings(['security.panel_ips' => ['10.0.0.0/8']]);
        $this->post('/panel/login', ['email' => $this->boss->email, 'password' => 'S3cret!pass'])->assertSessionHasErrors('email');
        $this->withServerVariables(['REMOTE_ADDR' => '10.2.3.4'])->post('/panel/login', ['email' => $this->boss->email, 'password' => 'S3cret!pass'])->assertRedirect('/panel');
        $this->boss->update(['allowed_ips' => ['10.9.9.9']]);
        $this->app['auth']->forgetGuards(); // هر درخواست واقعی مدیر را دوباره از دیتابیس می‌خواند
        $this->withServerVariables(['REMOTE_ADDR' => '10.2.3.4'])->get('/panel')->assertRedirect('/panel/login');
        $this->assertGuest('admin');
    }

    public function test_disabled_admin_is_thrown_out_at_once(): void
    {
        $sales = $this->admin('sales');
        $this->acting($sales)->get('/panel/r/orders')->assertOk();
        $sales->update(['is_active' => false]);
        $this->get('/panel/r/orders')->assertRedirect('/panel/login');
        $this->assertGuest('admin');
    }

    public function test_forced_two_factor_leads_to_the_profile_page(): void
    {
        $this->settings(['security.force_2fa' => true]);
        $this->acting()->get('/panel/r/orders')->assertRedirect('/panel/profile');
        $this->get('/panel/profile')->assertOk();
        $secret = (string) session('2fa_setup');
        $this->post('/panel/profile/2fa', ['code' => '123'])->assertSessionHasErrors('code');
        $this->post('/panel/profile/2fa', ['code' => Totp::code($secret)])->assertSessionHas('recovery');
        $this->get('/panel/r/orders')->assertOk();
    }

    public function test_changing_the_telegram_id_needs_the_password(): void
    {
        $this->acting()->post('/panel/profile', ['name' => 'رضا', 'email' => $this->boss->email, 'telegram_id' => 555])->assertSessionHasErrors('current');
        $this->post('/panel/profile', ['name' => 'رضا', 'email' => $this->boss->email, 'telegram_id' => 555, 'current' => 'S3cret!pass'])->assertSessionHasNoErrors();
        $this->assertSame(555, $this->boss->refresh()->telegram_id);
        $this->post('/panel/profile/password', ['current' => 'S3cret!pass', 'password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
        $this->post('/panel/profile/password', ['current' => 'S3cret!pass', 'password' => 'NewPass12345', 'password_confirmation' => 'NewPass12345'])->assertSessionHasNoErrors();
        $this->get('/panel')->assertOk();
    }

    public function test_security_headers_are_present(): void
    {
        $response = $this->get('/panel/login')->assertOk();
        $policy = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'self' 'nonce-", $policy);
        $this->assertStringContainsString("frame-ancestors 'self'", $policy);
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        preg_match("/'nonce-([^']+)'/", $policy, $m);
        $this->assertStringContainsString('nonce="'.$m[1].'"', (string) $response->getContent());
    }
}
