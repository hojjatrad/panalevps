<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Models\WebhookEndpoint;
use App\Panel\Action;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use App\Services\Integrations\WebhookDispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class WebhookEndpointResource extends Resource
{
    public static function key(): string
    {
        return 'webhooks';
    }

    public static function model(): string
    {
        return WebhookEndpoint::class;
    }

    public static function label(): string
    {
        return 'وب‌هوک خروجی';
    }

    public static function plural(): string
    {
        return 'وب‌هوک‌های خروجی';
    }

    public static function permission(): string
    {
        return 'settings';
    }

    public static function icon(): string
    {
        return 'webhooks-logo';
    }

    public static function color(): string
    {
        return 'slate';
    }

    public static function help(): string
    {
        return 'رویدادهای فروش را به سایت یا برنامه دیگر خبر می‌دهد. هر درخواست با کلید مخفی امضا می‌شود.';
    }

    public static function links(): array
    {
        return [['label' => 'راهنمای وب‌هوک', 'url' => '/docs/api#webhooks', 'icon' => 'book-open-text']];
    }

    public static function inBot(): bool
    {
        return false;
    }

    public function fields(?Model $record): array
    {
        return [Field::text('name', 'نام')->required()->rules('max:80'), Field::text('url', 'آدرس')->required()->ltr()->full()->rules('url:https,http', 'max:500'), $this->botField(), Field::multi('events', 'رویدادها', WebhookDispatcher::EVENTS)->required()->full(), Field::secret('secret', 'کلید امضا')->help('خالی بگذارید تا خودکار ساخته شود.'), Field::toggle('is_active', 'فعال')->default(true)];
    }

    public function saving(array $data, ?Model $record): array
    {
        if ($record === null && empty($data['secret'])) {
            $data['secret'] = Str::random(40);
            session()->flash('copy', ['کلید امضا' => $data['secret']]);
        } elseif ($record !== null && array_key_exists('secret', $data) && empty($data['secret'])) {
            unset($data['secret']);
        }

        return [...$data, 'failures' => 0];
    }

    public function columns(): array
    {
        return [Column::text('name', 'نام'), Column::code('url', 'آدرس'), Column::badge('failures', 'خطای پشت سر هم', ['0' => ['سالم', 'emerald']])->value(fn (WebhookEndpoint $w): string => (string) $w->failures), $this->botColumn()];
    }

    public function actions(): array
    {
        return [Action::make('test', 'ارسال آزمایشی', 'paper-plane', fn (WebhookEndpoint $w): string => app(WebhookDispatcher::class)->test($w))->style('success')];
    }
}
