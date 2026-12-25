<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Core\Support\Fa;
use App\Enums\OrderStatus;
use App\Exceptions\ShopException;
use App\Models\Bot;
use App\Models\Reseller;
use App\Models\User;
use App\Panel\Action;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Filter;
use App\Panel\Resource;
use App\Services\Bots\BotManager;
use App\Services\Resellers\ResellerService;
use App\Telegram\Api\TelegramException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class BotResource extends Resource
{
    private const TYPES = ['main' => ['اصلی', 'indigo'], 'branch' => ['شعبه', 'sky'], 'reseller' => ['نماینده', 'amber']];

    public static function key(): string
    {
        return 'bots';
    }

    public static function model(): string
    {
        return Bot::class;
    }

    public static function label(): string
    {
        return 'ربات';
    }

    public static function plural(): string
    {
        return 'ربات‌ها';
    }

    public static function permission(): string
    {
        return 'bots';
    }

    public static function icon(): string
    {
        return 'robot';
    }

    public static function color(): string
    {
        return 'sky';
    }

    public static function help(): string
    {
        return 'هر ربات فروشگاه، قیمت، درگاه و حسابداری جدا دارد. توکن را از @BotFather بگیرید.';
    }

    public static function sortable(): bool
    {
        return true;
    }

    public static function inBot(): bool
    {
        return false;
    }

    public static function duplicable(): bool
    {
        return false;
    }

    public static function scoped(): bool
    {
        return true;
    }

    public function fields(?Model $record): array
    {
        return [
            Field::secret('token', 'توکن ربات')->required()->full()->help('نام و آیدی ربات خودکار از تلگرام خوانده می‌شود.'), Field::text('name', 'نام در پنل')->rules('max:80'), ...($record === null ? [Field::select('type', 'نوع', ['main' => 'اصلی', 'branch' => 'شعبه (شریک یا برند دوم)'])->required()->default('main')] : []),
            Field::color('color', 'رنگ برند')->default('#6366f1')->help('در کیوآر و مینی‌اپ استفاده می‌شود.'), Field::image('logo', 'لوگو'), Field::textarea('description', 'توضیح')->full()->rules('max:500'), Field::toggle('is_active', 'فعال')->default(true),
        ];
    }

    public static function botKey(): string
    {
        return 'id';
    }

    public function create(array $data, array $input): Model
    {
        $bot = app(BotManager::class)->register((string) $data['token'], (string) ($data['type'] ?? 'main'), null, array_filter(array_diff_key($data, ['token' => 1, 'type' => 1]), fn ($v): bool => $v !== null));
        try {
            app(BotManager::class)->setWebhook($bot);
        } catch (ShopException $e) {
            report($e); // ربات ثبت شده؛ وب‌هوک را بعد از فعال شدن SSL با دکمه «ثبت وب‌هوک» می‌توان ساخت
        }

        return $bot;
    }

    public function saving(array $data, ?Model $record): array
    {
        if ($record !== null && ! empty($data['token'])) {
            $me = app(BotManager::class)->inspect((string) $data['token']);
            $data += ['telegram_id' => $me['id']];
            $data['username'] = $me['username'];
        }
        if (array_key_exists('name', $data) && trim((string) $data['name']) === '') {
            unset($data['name']);
        }

        return $data;
    }

    public function columns(): array
    {
        return [
            Column::text('name', 'نام'), Column::code('username', 'آیدی')->value(fn (Bot $b): string => '@'.$b->username), Column::badge('type', 'نوع', self::TYPES), Column::number('users_count', 'کاربر')->sortable()->value(fn (Bot $b): int => (int) $b->users_count), Column::money('month', 'فروش ۳۰ روز')->value(fn (Bot $b): int => (int) $b->month),
            Column::badge('webhook', 'وب‌هوک', ['1' => ['وصل', 'emerald'], '0' => ['ثبت‌نشده', 'rose']])->value(fn (Bot $b): string => $b->webhook_set_at !== null ? '1' : '0'), Column::date('last_update_at', 'آخرین پیام')->secondary(),
        ];
    }

    public function query(Builder $query): void
    {
        $query->withCount('users')->withSum(['orders as month' => fn ($q) => $q->where('status', OrderStatus::Completed)->where('completed_at', '>=', now()->subDays(30))], 'total');
    }

    public function search(): array
    {
        return ['name', 'username'];
    }

    public function filters(): array
    {
        return [Filter::make('type', 'نوع', array_map(fn (array $t): string => $t[0], self::TYPES))];
    }

    public function actions(): array
    {
        return [
            Action::make('webhook', 'ثبت وب‌هوک', 'plugs-connected', function (Bot $b): string {
                app(BotManager::class)->setWebhook($b);

                return 'وب‌هوک @'.$b->username.' ثبت شد.';
            })->style('success')->bulk(),
            Action::make('status', 'وضعیت وب‌هوک', 'pulse', function (Bot $b): array {
                try {
                    $info = app(BotManager::class)->webhookInfo($b);
                } catch (TelegramException $e) {
                    throw new ShopException('تلگرام پاسخ نداد: '.$e->getMessage());
                }

                return ['message' => $info['ok'] ? 'وب‌هوک درست ثبت شده است.' : 'وب‌هوک به آدرس دیگری وصل است یا ثبت نشده.', 'steps' => [['step' => 'آدرس', 'ok' => $info['ok'], 'message' => $info['url'] ?: 'خالی'], ['step' => 'پیام در صف تلگرام', 'ok' => $info['pending'] < 50, 'message' => Fa::digits($info['pending'])], ['step' => 'آخرین خطا', 'ok' => $info['error'] === null, 'message' => $info['error'] ?? 'ندارد']]];
            }),
        ];
    }

    public function toggle(Model $record, bool $active): void
    {
        /** @var Bot $record */
        $record->update(['is_active' => $active]); // ربات خاموش، پیام «در حال تعمیر» می‌دهد
    }

    public function dependents(Model $record): array
    {
        return ['کاربر' => User::query()->where('bot_id', $record->getKey())->count()];
    }

    public function trash(Model $record): void
    {
        /** @var Bot $record */
        app(BotManager::class)->removeWebhook($record);
        $record->delete();
        $record->reseller_id !== null && ($reseller = Reseller::query()->find($record->reseller_id)) !== null && app(ResellerService::class)->syncAccess($reseller);
    }
}
