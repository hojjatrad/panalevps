<?php

declare(strict_types=1);

namespace App\Telegram\Handlers;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Models\Faq;
use App\Models\Tutorial;
use App\Repositories\ContentRepository;
use App\Repositories\UserRepository;
use App\Services\Integrations\ExternalShop;
use App\Services\Orders\PricingService;
use App\Telegram\Ctx;
use App\Telegram\Pipeline\Gatekeeper;
use App\Telegram\Support\Btn;
use App\Telegram\Support\Screen;
use Illuminate\Support\HtmlString;

/** پروفایل، زیرمجموعه‌گیری، اعلان‌ها، آموزش‌ها و سؤالات متداول. */
final class AccountHandler
{
    public const NOTICES = ['volume' => 'یادآوری پایان حجم', 'expiry' => 'یادآوری پایان زمان', 'offers' => 'تخفیف‌ها و خبرها', 'connect' => 'اتصال و وضعیت سرویس'];

    public const OS = ['android' => ['🤖', 'اندروید'], 'ios' => ['🍏', 'آیفون و آیپد'], 'windows' => ['🪟', 'ویندوز'], 'macos' => ['💻', 'مک'], 'linux' => ['🐧', 'لینوکس'], 'tv' => ['📺', 'تلویزیون'], 'router' => ['📶', 'مودم و روتر']];

    public function __construct(private readonly PricingService $pricing, private readonly Gatekeeper $gate, private readonly UserRepository $users, private readonly ContentRepository $content, private readonly ExternalShop $website) {}

    public function profile(Ctx $ctx): void
    {
        $u = $ctx->user;
        $reseller = $this->pricing->resellerOf($u);
        $totals = $this->users->totals($u);
        $ctx->show(Screen::make(bt('profile.main', [
            'name' => $u->displayName(), 'id' => (string) $u->telegram_id, 'phone' => $u->phone ?: bt('profile.no_phone'), 'level' => $reseller !== null ? trim($reseller->tier?->emoji.' '.bt('profile.reseller', ['tier' => $reseller->tier->name ?? ''])) : bt('profile.normal'), 'joined' => Jalali::format($u->created_at, 'Y/m/d'),
            'services' => Fa::digits($totals['services']), 'orders' => Fa::digits($totals['orders']), 'spent' => Fa::money($totals['spent']), 'balance' => Fa::money($u->balance),
        ]))->row(Btn::cb(bt('profile.notices'), 'nt'), $u->phone_verified_at === null ? Btn::cb(bt('profile.add_phone'), 'ph') : null)->row(Btn::cb(bt('wallet.open'), 'w'), Btn::cb(bt('referral.open'), 'ref'))->back());
    }

    /** مشتری سایت با لینک اختصاصی خودش وارد ربات شده است؛ دو حساب یکی می‌شوند. */
    public function linkWebsite(Ctx $ctx): void
    {
        if (! $this->website->claim($ctx->user, (string) ($ctx->args[0] ?? ''))) {
            $ctx->show(Screen::make(bt('profile.web_invalid'))->row(Btn::cb(bt('common.my_services'), 's'))->back());

            return;
        }
        $user = $ctx->user->refresh();
        $ctx->show(Screen::make(bt('profile.web_linked', ['services' => Fa::digits($user->services()->count()), 'balance' => Fa::money($user->balance)]))->row(Btn::cb(bt('common.my_services'), 's', 'success'))->back());
    }

    public function askPhone(Ctx $ctx): void
    {
        $ctx->ask('phone');
        $ctx->say($this->gate->phoneScreen('profile.ask_phone'));
    }

    public function phoneSent(Ctx $ctx): void
    {
        if ($this->gate->savePhone($ctx)) {
            $ctx->clearState();
            $this->profile($ctx);
        }
    }

    public function notices(Ctx $ctx): void
    {
        $key = $ctx->args[0] ?? '';
        if (isset(self::NOTICES[$key])) {
            $ctx->user->forceFill(['notify' => [...($ctx->user->notify ?? []), $key => ! $ctx->user->wantsNotice($key)]])->saveQuietly();
        }
        $screen = Screen::make(bt('profile.notices_text'));
        foreach (self::NOTICES as $k => $label) {
            $screen->row(Btn::cb(($ctx->user->wantsNotice($k) ? '✅ ' : '⬜️ ').$label, 'nt:'.$k));
        }
        $ctx->show($screen->back('me'));
    }

    public function referral(Ctx $ctx): void
    {
        $u = $ctx->user;
        $link = $ctx->bot->link('ref_'.$u->referral_code);
        $stats = $this->users->referralStats($u);
        $bonus = (int) setting('referral.join_bonus', 0);
        $ctx->show(Screen::make(bt('referral.main', [
            'percent' => Fa::digits((int) setting('referral.percent', 10)), 'link' => $link, 'count' => Fa::digits($stats['invited']), 'buyers' => Fa::digits($stats['buyers']), 'earned' => Fa::money($stats['earned']),
            'bonus' => new HtmlString($bonus > 0 ? "\n".bt('referral.bonus', ['amount' => Fa::money($bonus)]) : ''), 'rule' => bt(setting('referral.first_only', false) ? 'referral.first_only' : 'referral.every'),
        ]))->row(Btn::copy(bt('referral.copy'), $link), Btn::url(bt('referral.share'), 'https://t.me/share/url?url='.rawurlencode($link).'&text='.rawurlencode(bt('referral.share_text', ['brand' => setting('general.brand', '')]))))->back());
    }

    public function help(Ctx $ctx): void
    {
        $have = $this->content->systems($ctx->bot->id);
        $buttons = collect(self::OS)->only($have)->map(fn (array $os, string $key): array => Btn::cb($os[0].' '.$os[1], 'ho:'.$key))->values();
        $ctx->show(Screen::make(bt($buttons->isEmpty() ? 'help.empty' : 'help.main'))->grid($buttons)->row(Btn::cb(bt('help.faq'), 'q'), Btn::cb(bt('ticket.open'), 't'))->back());
    }

    public function helpOs(Ctx $ctx): void
    {
        $os = (string) ($ctx->args[0] ?? '');
        $items = $this->content->tutorials($ctx->bot->id, $os);
        if ($items->count() === 1) {
            $ctx->args = [(string) $items[0]->id];
            $this->tutorial($ctx);

            return;
        }
        $ctx->show(Screen::make(bt('help.os', ['os' => self::OS[$os][1] ?? '']))->grid($items->map(fn (Tutorial $t): array => Btn::cb('📖 '.$t->title, 'hv:'.$t->id)), 1)->back('h'));
    }

    public function tutorial(Ctx $ctx): void
    {
        $t = $this->content->tutorial($ctx->bot->id, $ctx->arg(0));
        if ($t === null) {
            $this->help($ctx);

            return;
        }
        $screen = Screen::make('<b>📖 '.e($t->title)."</b>\n\n".$t->body);
        foreach ($t->links ?? [] as $link) {
            if (! empty($link['url'])) {
                $screen->row(Btn::url('⬇️ '.(($link['title'] ?? '') ?: bt('common.open_link')), (string) $link['url']));
            }
        }
        $ctx->show($screen->back('h')->media($t->media_type === 'video' ? 'video' : 'photo', $t->media));
    }

    public function faq(Ctx $ctx): void
    {
        $items = $this->content->faqs($ctx->bot->id);
        $ctx->show(Screen::make(bt($items->isEmpty() ? 'help.no_faq' : 'help.faq_text'))->grid($items->map(fn (Faq $f): array => Btn::cb('❓ '.$f->question, 'qv:'.$f->id)), 1)->row(Btn::cb(bt('ticket.open'), 't'))->back());
    }

    public function faqView(Ctx $ctx): void
    {
        $f = $this->content->faq($ctx->bot->id, $ctx->arg(0));
        $f === null ? $this->faq($ctx) : $ctx->show(Screen::make('<b>❓ '.e($f->question)."</b>\n\n".$f->answer)->back('q'));
    }

    public function terms(Ctx $ctx): void
    {
        $ctx->show(Screen::make(bt('help.terms', ['text' => trim((string) setting('bot.terms', '')) ?: '—']))->back());
    }
}
