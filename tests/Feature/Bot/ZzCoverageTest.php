<?php

declare(strict_types=1);

namespace Tests\Feature\Bot;

use App\Telegram\BotRouter;
use Tests\BotTestCase;
use Tests\Support\Chatter;

/** آخرین تست ربات: هر دکمه‌ای که در مسیریاب ثبت شده باید دست‌کم در یک تست واقعاً زده شده باشد. */
final class ZzCoverageTest extends BotTestCase
{
    public function test_every_registered_button_was_pressed_somewhere(): void
    {
        if (count(Chatter::$pressed) < 90) {
            $this->markTestSkipped('فقط همراه همه تست‌های ربات معنا دارد.');
        }
        $this->assertSame([], array_values(array_diff(app(BotRouter::class)->verbs(), array_keys(Chatter::$pressed))), 'این دکمه‌ها در هیچ تستی زده نشده‌اند');
    }
}
