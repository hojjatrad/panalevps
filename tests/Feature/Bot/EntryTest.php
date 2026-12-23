<?php

declare(strict_types=1);

namespace Tests\Feature\Bot;

use App\Models\BotButton;
use App\Models\RequiredChannel;
use App\Models\User;
use Tests\BotTestCase;

final class EntryTest extends BotTestCase
{
    public function test_start_registers_the_user_and_shows_the_menu(): void
    {
        $sara = $this->chatter()->start();
        $sara->see('موجودی', 'خرید سرویس', 'سرویس‌های من', 'کیف پول', 'پشتیبانی')->dontSee('مدیریت', 'قوانین', 'جایزه');
        $this->assertSame('سارا', $sara->user()->first_name);
        $sara->start();
        $this->assertSame(1, User::query()->count());
    }

    public function test_menu_edits_the_same_message_instead_of_sending_new_ones(): void
    {
        $sara = $this->chatter()->start();
        $sara->tap('کیف پول')->tap('بازگشت')->tap('حساب من')->tap('بازگشت')->tap('آموزش');
        $this->assertCount(1, $sara->messages());
    }

    public function test_menu_changes_apply_at_once(): void
    {
        $sara = $this->chatter()->start();
        BotButton::query()->where('key', 'faq')->sole()->update(['is_active' => false]);
        BotButton::query()->where('key', 'shop')->sole()->update(['text' => 'فروشگاه ما']);
        $sara->start()->see('فروشگاه ما')->dontSee('سؤالات متداول', 'خرید سرویس');
    }

    public function test_custom_submenu_with_conditions(): void
    {
        $menu = BotButton::query()->create(['text' => 'بیشتر', 'action' => 'submenu', 'row' => 9, 'payload' => ['text' => 'سلام {name}، موجودی: {balance}']]);
        BotButton::query()->create(['text' => 'سایت ما', 'action' => 'url', 'payload' => ['url' => 'https://example.com'], 'parent_id' => $menu->id]);
        BotButton::query()->create(['text' => 'فقط نماینده‌ها', 'action' => 'text', 'payload' => ['text' => 'x'], 'parent_id' => $menu->id, 'conditions' => ['roles' => ['reseller']]]);
        $this->chatter()->start()->tap('بیشتر')->see('سلام سارا', 'سایت ما')->dontSee('فقط نماینده‌ها')->tap('بازگشت')->see('خرید سرویس');
    }

    public function test_reply_keyboard_button_wins_over_a_pending_question(): void
    {
        BotButton::query()->create(['text' => 'کیف پول من', 'action' => 'system', 'payload' => ['section' => 'wallet'], 'keyboard' => 'reply']);
        $sara = $this->chatter()->start();
        $sara->tap('کیف پول')->tap('ثبت کد هدیه')->see('کد هدیه را بفرستید');
        $sara->send('کیف پول من')->see('موجودی');
        $this->assertNull($sara->user()->state);
    }

    public function test_blocked_user_and_maintenance(): void
    {
        $sara = $this->chatter()->start();
        $sara->user()->update(['is_active' => false, 'block_reason' => 'پرداخت جعلی']);
        $sara->start()->see('بسته شده', 'پرداخت جعلی');
        $this->settings(['general.maintenance' => true]);
        $this->chatter()->start()->see('در حال به‌روزرسانی');
        $boss = $this->chatter('مدیر');
        $this->admin('super', $boss->id);
        $boss->start()->see('خرید سرویس', 'مدیریت');
    }

    public function test_captcha_blocks_until_the_right_answer(): void
    {
        $this->settings(['bot.captcha' => true]);
        $sara = $this->chatter()->start()->see('ربات نیستید');
        $names = ['سیب' => '🍎', 'موز' => '🍌', 'انگور' => '🍇', 'هندوانه' => '🍉', 'توت‌فرنگی' => '🍓', 'لیمو' => '🍋', 'هویج' => '🥕', 'گیلاس' => '🍒'];
        $answer = collect($names)->first(fn (string $emoji, string $name): bool => str_contains($sara->screen(), 'روی '.$name.' بزنید'));
        $wrong = collect($sara->buttons())->first(fn (string $b): bool => $b !== $answer);
        $sara->tap($wrong)->see('ربات نیستید');
        $this->assertStringContainsString('اشتباه', $sara->toast);
        $answer = collect($names)->first(fn (string $emoji, string $name): bool => str_contains($sara->screen(), 'روی '.$name.' بزنید'));
        $sara->tap($answer)->see('خرید سرویس');
        $sara->start()->see('خرید سرویس');
    }

    public function test_forced_join_checks_every_channel(): void
    {
        $this->settings(['bot.forced_join' => true]);
        RequiredChannel::query()->create(['title' => 'کانال اخبار', 'chat_id' => '@news_channel']);
        RequiredChannel::query()->create(['title' => 'کانال آموزش', 'chat_id' => '-100555', 'invite_link' => 'https://t.me/+abc']);
        $sara = $this->chatter()->start()->see('عضو ۲ کانال', 'کانال اخبار', 'کانال آموزش');
        $this->sim->members['@news_channel:'.$sara->id] = 'member';
        $sara->tap('عضو شدم')->see('عضو ۱ کانال', 'کانال آموزش')->dontSee('کانال اخبار');
        $this->sim->members['-100555:'.$sara->id] = 'member';
        $sara->tap('عضو شدم')->see('خرید سرویس');
    }

    public function test_phone_gate_accepts_only_the_users_own_iranian_number(): void
    {
        $this->settings(['bot.phone_required' => true, 'bot.phone_iran_only' => true]);
        $sara = $this->chatter()->start()->see('شماره تلفن خود را');
        $sara->contact('989121234567', 5)->see('شماره خودتان');
        $sara->contact('4915112345678')->see('فقط شماره موبایل ایران');
        $sara->contact('989121234567')->see('خرید سرویس');
        $this->assertSame('+989121234567', $sara->user()->phone);
    }

    public function test_referral_and_garbage_input(): void
    {
        $ali = $this->chatter('علی')->start();
        $sara = $this->chatter()->start('ref_'.$ali->user()->referral_code);
        $this->assertSame($ali->user()->id, $sara->user()->referrer_id);
        $sara->send('سلام خوبی؟ <b>')->see('متوجه پیام شما نشدم');
        $sara->press('zz:1:2');
        $this->assertStringContainsString('دیگر کار نمی‌کند', $sara->toast);
        $sara->press('p:999999');
        $sara->press('sv:999999');
        $sara->press('a');
        $this->assertStringContainsString('دسترسی ندارید', $sara->toast);
        $sara->press('a.r:users');
        $this->assertStringContainsString('دسترسی ندارید', $sara->toast);
    }
}
