<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Core\Support\Fa;
use App\Models\Campaign;
use App\Models\CampaignEntry;
use App\Panel\Action;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Filter;
use App\Panel\Resource;
use App\Services\Marketing\CampaignService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class CampaignResource extends Resource
{
    private const PRIZES = ['balance' => 'شارژ کیف پول (تومان)', 'coupon' => 'کد تخفیف (درصد)', 'points' => 'امتیاز', 'nothing' => 'پوچ'];

    public static function key(): string
    {
        return 'campaigns';
    }

    public static function model(): string
    {
        return Campaign::class;
    }

    public static function label(): string
    {
        return 'کمپین';
    }

    public static function plural(): string
    {
        return 'کمپین‌ها';
    }

    public static function permission(): string
    {
        return 'marketing';
    }

    public static function icon(): string
    {
        return 'confetti';
    }

    public static function color(): string
    {
        return 'pink';
    }

    public static function help(): string
    {
        return 'گردونه شانس، جایزه عضویت، قرعه‌کشی، بازگشت خرید و هدیه ورود. سقف بودجه جلوی هزینه ناخواسته را می‌گیرد.';
    }

    public function fields(?Model $record): array
    {
        return [
            Field::text('name', 'نام')->required()->rules('max:80'), Field::select('type', 'نوع', Campaign::TYPES)->required()->default('wheel'), Field::textarea('description', 'توضیح برای کاربر')->full()->rules('max:1000'),
            Field::select('config.limit', 'سهم چرخش', ['daily' => 'روزی یک بار', 'once' => 'فقط یک بار', 'purchase' => 'با هر خرید یک بار'])->default('daily')->showIf('type', 'wheel'),
            Field::repeater('config.prizes', 'جایزه‌ها', [Field::text('label', 'عنوان')->required(), Field::select('type', 'نوع', self::PRIZES)->required()->default('balance'), Field::number('value', 'مقدار')->default(0), Field::number('weight', 'شانس')->required()->default(10)->rules('min:1')])->showIf('type', 'wheel')->full()->help('شانس هر جایزه نسبت به جمع شانس‌هاست؛ مثلاً ۵ از ۱۰۰ یعنی پنج درصد.'),
            Field::text('config.chat_id', 'آیدی کانال')->ltr()->showIf('type', 'join_reward')->required()->placeholder('@channel')->help('ربات باید ادمین کانال باشد.'), Field::text('config.link', 'لینک عضویت')->ltr()->showIf('type', 'join_reward')->rules('url'),
            Field::select('config.prize_type', 'نوع جایزه', array_diff_key(self::PRIZES, ['nothing' => 1]))->default('balance')->showIf('type', 'join_reward', 'lottery', 'welcome'), Field::number('config.amount', 'مقدار جایزه')->showIf('type', 'join_reward', 'lottery', 'welcome')->required(),
            Field::number('config.winners', 'تعداد برنده')->default(1)->showIf('type', 'lottery')->rules('min:1', 'max:1000'), Field::number('config.percent', 'درصد بازگشت')->showIf('type', 'cashback')->required()->rules('min:1', 'max:100'), Field::money('config.max', 'سقف بازگشت')->showIf('type', 'cashback')->suffix('تومان'),
            Field::money('config.min_order', 'حداقل خرید')->default(0)->showIf('type', 'cashback', 'lottery')->suffix('تومان'), Field::money('budget', 'سقف بودجه')->suffix('تومان')->help('با پر شدن سقف، جایزه نقدی داده نمی‌شود. خالی یعنی بدون سقف.'), $this->botField(), ...Field::schedule(),
        ];
    }

    public function columns(): array
    {
        return [Column::text('name', 'نام'), Column::badge('type', 'نوع', array_map(fn (string $l): array => [$l, 'pink'], Campaign::TYPES)), Column::number('entries_count', 'شرکت‌کننده'), Column::money('spent', 'هزینه شده')->sortable(), Column::date('active_until', 'پایان')->sortable(), $this->botColumn()];
    }

    public function query(Builder $query): void
    {
        $query->withCount('entries');
    }

    public function with(): array
    {
        return ['bot'];
    }

    public function filters(): array
    {
        return [Filter::make('type', 'نوع', Campaign::TYPES), $this->botFilter()];
    }

    public function notDuplicated(): array
    {
        return ['spent', 'entries_count'];
    }

    public function actions(): array
    {
        return [Action::make('draw', 'انجام قرعه‌کشی', 'dice-five', function (Campaign $c): array {
            $winners = app(CampaignService::class)->draw($c);

            return ['message' => Fa::digits($winners->count()).' برنده انتخاب شد.', 'steps' => $winners->map(fn (CampaignEntry $e): array => ['step' => $e->user->displayName(), 'ok' => true, 'message' => (string) $e->result])->values()->all()];
        })->visible(fn (Campaign $c): bool => $c->type === 'lottery' && $c->is_active)->confirm('برنده‌ها همین حالا انتخاب و جایزه‌شان پرداخت می‌شود و کمپین بسته می‌شود.')->style('success')];
    }
}
