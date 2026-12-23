<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Exceptions\ShopException;
use App\Models\Bot;
use App\Models\RequiredChannel;
use App\Panel\Action;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use App\Telegram\Api\TelegramClient;
use App\Telegram\Api\TelegramException;
use Illuminate\Database\Eloquent\Model;

final class RequiredChannelResource extends Resource
{
    public static function key(): string
    {
        return 'channels';
    }

    public static function model(): string
    {
        return RequiredChannel::class;
    }

    public static function label(): string
    {
        return 'کانال اجباری';
    }

    public static function plural(): string
    {
        return 'کانال‌های اجباری';
    }

    public static function permission(): string
    {
        return 'content';
    }

    public static function icon(): string
    {
        return 'megaphone-simple';
    }

    public static function color(): string
    {
        return 'sky';
    }

    public static function help(): string
    {
        return 'کاربر تا عضو این کانال‌ها نشود نمی‌تواند از ربات استفاده کند. ربات باید ادمین کانال باشد و گزینه «عضویت اجباری» در تنظیمات روشن باشد.';
    }

    public static function sortable(): bool
    {
        return true;
    }

    public static function duplicable(): bool
    {
        return false;
    }

    public function fields(?Model $record): array
    {
        return [Field::text('title', 'عنوان')->required()->rules('max:100'), Field::text('chat_id', 'آیدی کانال')->required()->ltr()->placeholder('@channel یا -100123')->rules('regex:/^(@[A-Za-z0-9_]{4,}|-100\\d{5,})$/'), Field::text('invite_link', 'لینک عضویت')->ltr()->rules('url', 'max:200')->help('برای کانال خصوصی لازم است.'), $this->botField(), Field::toggle('is_active', 'فعال')->default(true)];
    }

    public function columns(): array
    {
        return [Column::text('title', 'عنوان'), Column::code('chat_id', 'آیدی'), $this->botColumn()];
    }

    public function with(): array
    {
        return ['bot'];
    }

    public function search(): array
    {
        return ['title', 'chat_id'];
    }

    public function actions(): array
    {
        return [Action::make('check', 'بررسی دسترسی ربات', 'pulse', function (RequiredChannel $c): string {
            $bot = $c->bot ?? Bot::query()->active()->orderBy('id')->firstOrFail();
            try {
                $tg = TelegramClient::for($bot);
                $member = (array) $tg->call('getChatMember', ['chat_id' => $c->chat_id, 'user_id' => $bot->telegram_id ?? ((array) $tg->call('getMe'))['id']]);
            } catch (TelegramException $e) {
                throw new ShopException('ربات به کانال دسترسی ندارد: '.$e->getMessage());
            }

            return ($member['status'] ?? '') === 'administrator' ? 'ربات @'.$bot->username.' ادمین کانال است.' : throw new ShopException('ربات @'.$bot->username.' ادمین این کانال نیست.');
        })->style('success')];
    }
}
