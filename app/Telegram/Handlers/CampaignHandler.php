<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Exceptions\ShopException;
use App\Models\Campaign;
use App\Models\CampaignEntry;
use App\Services\Marketing\CampaignService;
use App\Telegram\Ctx;
use App\Telegram\Support\Btn;
use App\Telegram\Support\Screen;

/** جایزه‌ها: گردونه شانس، جایزه عضویت و قرعه‌کشی. */
final class CampaignHandler
{
    public function __construct(private readonly CampaignService $campaigns) {}

    public function index(Ctx $ctx): void
    {
        // لینک مستقیم کمپین: ?start=camp_12
        if ($ctx->arg(0) > 0) {
            $this->view($ctx);

            return;
        }
        $live = $this->campaigns->live($ctx->bot->id, 'wheel', 'join_reward', 'lottery');
        if ($live->count() === 1) {
            $ctx->args = [(string) $live[0]->id];
            $this->view($ctx);

            return;
        }
        $icon = ['wheel' => '🎡', 'join_reward' => '📢', 'lottery' => '🎟'];
        $ctx->show(Screen::make(bt($live->isEmpty() ? 'campaign.none' : 'campaign.list'))->grid($live->map(fn (Campaign $c): array => Btn::cb($icon[$c->type].' '.$c->name, 'cpv:'.$c->id)), 1)->back());
    }

    public function wheel(Ctx $ctx): void
    {
        $wheel = $this->campaigns->live($ctx->bot->id, 'wheel')->first() ?? throw new ShopException(bt('campaign.none'));
        $ctx->args = [(string) $wheel->id];
        $this->view($ctx);
    }

    public function view(Ctx $ctx): void
    {
        $c = $this->find($ctx);
        $until = $c->active_until !== null ? "\n\n".bt('campaign.until', ['date' => Jalali::format($c->active_until)]) : '';
        $text = '<b>'.e($c->name).'</b>'.($c->description ? "\n\n".e($c->description) : '');
        $mine = CampaignEntry::query()->where('campaign_id', $c->id)->where('user_id', $ctx->user->id);
        if ($c->type === 'wheel') {
            $key = $this->campaigns->wheelKey($ctx->user, $c);
            $prizes = $this->campaigns->prizes($c)->pluck('label')->map(fn ($l): string => '🎁 '.e((string) $l))->implode("\n");
            $ctx->show(Screen::make($text."\n\n".$prizes.$until)->row($key !== null ? Btn::cb(bt('campaign.spin'), 'cps:'.$c->id, 'success') : Btn::cb(bt('campaign.no_spin'), 'cpv:'.$c->id))->back());

            return;
        }
        if ($c->type === 'join_reward') {
            $done = $mine->exists();
            $link = (string) $c->option('link') ?: 'https://t.me/'.ltrim((string) $c->option('chat_id'), '@');
            $ctx->show(Screen::make($text."\n\n".bt($done ? 'campaign.join_done' : 'campaign.join_text', ['amount' => Fa::money((int) $c->option('amount'))]).$until)->row(! $done ? Btn::url(bt('campaign.join_open'), $link) : null)->row(! $done ? Btn::cb(bt('campaign.join_check'), 'cpj:'.$c->id, 'success') : null)->back());

            return;
        }
        $ctx->show(Screen::make($text."\n\n".bt('campaign.lottery_text', ['tickets' => Fa::digits($mine->count()), 'min' => Fa::money((int) $c->option('min_order')), 'winners' => Fa::digits((int) $c->option('winners', 1))]).$until)->row(Btn::cb(bt('shop.open'), 'shop', 'success'))->back());
    }

    public function spin(Ctx $ctx): void
    {
        $c = $this->find($ctx);
        $entry = $this->campaigns->spin($ctx->user, $c);
        $ctx->attempt('sendDice', ['chat_id' => $ctx->user->telegram_id, 'emoji' => '🎰']); // فقط برای هیجان؛ جایزه را سرور انتخاب کرده است
        $ctx->user->refresh();
        $ctx->say(Screen::make(bt($entry->is_winner ? 'campaign.won' : 'campaign.lost', ['prize' => (string) $entry->result]))->row(Btn::cb(bt('wallet.open'), 'w'), Btn::cb(bt('common.home'), 'menu')));
    }

    public function join(Ctx $ctx): void
    {
        $entry = $this->campaigns->claimJoin($ctx->user, $this->find($ctx));
        $ctx->show(Screen::make(bt('campaign.won', ['prize' => (string) $entry->result]))->row(Btn::cb(bt('wallet.open'), 'w'), Btn::cb(bt('common.home'), 'menu')));
    }

    private function find(Ctx $ctx): Campaign
    {
        return Campaign::query()->active()->forBot($ctx->bot->id)->whereIn('type', ['wheel', 'join_reward', 'lottery'])->find($ctx->arg(0)) ?? throw new ShopException(bt('campaign.none'));
    }
}
