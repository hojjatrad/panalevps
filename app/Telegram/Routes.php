<?php

declare(strict_types=1);

namespace App\Telegram;

use App\Telegram\Handlers\AccountHandler;
use App\Telegram\Handlers\AdminHandler;
use App\Telegram\Handlers\AdminResourceHandler;
use App\Telegram\Handlers\CampaignHandler;
use App\Telegram\Handlers\PaymentHandler;
use App\Telegram\Handlers\ResellerHandler;
use App\Telegram\Handlers\ServiceHandler;
use App\Telegram\Handlers\ShopHandler;
use App\Telegram\Handlers\TicketHandler;
use App\Telegram\Handlers\WalletHandler;
use App\Telegram\Pipeline\MenuService;

/** فهرست کامل دکمه‌ها، مرحله‌های گفتگو، دستورها و بخش‌های قابل انتخاب در منوساز. */
final class Routes
{
    public static function register(BotRouter $router): void
    {
        $router
            ->callbacks(MenuService::class, ['menu' => 'home', 'b' => 'openById'])
            ->callbacks(ShopHandler::class, ['shop' => 'open', 'br' => 'brand', 'cat' => 'category', 'p' => 'product', 'test' => 'test', 'buy' => 'buy', 'qty' => 'quantity', 'cgb' => 'customGb', 'cdy' => 'customDays', 'o' => 'showOrder', 'pay' => 'pay', 'cpn' => 'askCoupon', 'cpx' => 'removeCoupon', 'ocx' => 'cancel', 'oh' => 'history', 'ov' => 'details', 'oi' => 'pdf'])
            ->states(ShopHandler::class, ['custom_gb' => 'customGbTyped', 'custom_days' => 'customDaysTyped', 'coupon' => 'couponTyped'])
            ->callbacks(PaymentHandler::class, ['pm' => 'payOrder', 'tm' => 'topUp', 'pc' => 'check', 'px' => 'cancel', 'stars' => 'stars'])
            ->states(PaymentHandler::class, ['receipt' => 'receipt', 'txid' => 'txid'])
            ->callbacks(WalletHandler::class, ['w' => 'open', 'wt' => 'topUp', 'wa' => 'methods', 'wh' => 'history', 'wp' => 'payments', 'gift' => 'askGift', 'gb' => 'buyGift', 'lp' => 'points', 'wx' => 'askTransfer', 'wxc' => 'transferConfirmed'])
            ->states(WalletHandler::class, ['wallet_amount' => 'amountTyped', 'gift' => 'giftTyped', 'gift_amount' => 'giftAmountTyped', 'transfer_to' => 'transferTo', 'transfer_amount' => 'transferAmount'])
            ->callbacks(ServiceHandler::class, [
                's' => 'index', 'sv' => 'view', 'sl' => 'link', 'sc' => 'configs', 'sr' => 'renew', 'srp' => 'renewWith', 'sa' => 'toggleAuto', 'sg' => 'addVolume', 'sd' => 'addDays', 'sgx' => 'buyVolume', 'sdx' => 'buyDays', 'st' => 'toggle', 'sx' => 'askRevoke', 'sxx' => 'revoke',
                'sm' => 'locations', 'smm' => 'changeLocation', 'sp' => 'protocols', 'spp' => 'changeProtocol', 'sf' => 'askTransfer', 'sfc' => 'transfer', 'sac' => 'account', 'sap' => 'newPassword', 'sao' => 'askPassword', 'saa' => 'toggleAccount', 'sal' => 'logoutAll', 'srn' => 'askName', 'sdl' => 'askDelete', 'sdd' => 'delete', 'scl' => 'askClaim',
                'srb' => 'reserveProducts', 'srbp' => 'reserveTargets', 'srbs' => 'reserveWith', 'sw' => 'reservations', 'swx' => 'cancelReservation',
            ])
            ->states(ServiceHandler::class, ['addon' => 'addonTyped', 'service_transfer' => 'transferTyped', 'app_password' => 'passwordTyped', 'service_name' => 'nameTyped', 'claim' => 'claimTyped'])
            ->callbacks(TicketHandler::class, ['t' => 'index', 'tn' => 'create', 'td' => 'department', 'tv' => 'view', 'tr' => 'askReply', 'tc' => 'close', 'tt' => 'rate'])
            ->states(TicketHandler::class, ['ticket_new' => 'createTyped', 'ticket_reply' => 'replyTyped'])
            ->callbacks(AccountHandler::class, ['me' => 'profile', 'ph' => 'askPhone', 'nt' => 'notices', 'ref' => 'referral', 'h' => 'help', 'ho' => 'helpOs', 'hv' => 'tutorial', 'q' => 'faq', 'qv' => 'faqView', 'terms' => 'terms', 'web' => 'linkWebsite'])
            ->states(AccountHandler::class, ['phone' => 'phoneSent'])
            ->callbacks(CampaignHandler::class, ['cp' => 'index', 'cpw' => 'wheel', 'cpv' => 'view', 'cps' => 'spin', 'cpj' => 'join'])
            ->callbacks(ResellerHandler::class, ['rs' => 'open', 'rsa' => 'askApply', 'rsb' => 'bots', 'rsn' => 'askToken', 'rst' => 'toggleBot', 'rss' => 'subs', 'rsi' => 'invoices', 'rsk' => 'apiKey', 'rskn' => 'newApiKey', 'rsp' => 'offers', 'rspe' => 'askOffer', 'rspt' => 'toggleOffer', 'rsl' => 'panelLogin', 'rslr' => 'panelReset', 'rsr' => 'report', 'rsw' => 'chargeSales', 'rswm' => 'chargeMethods', 'rswp' => 'chargePay'])
            ->states(ResellerHandler::class, ['reseller_request' => 'applyTyped', 'reseller_token' => 'tokenTyped', 'reseller_offer' => 'offerTyped'])
            ->callbacks(AdminHandler::class, [
                'a' => 'home', 'a.mt' => 'maintenance', 'a.rp' => 'report', 'a.rr' => 'resellerReport', 'a.rrv' => 'resellerView', 'a.rrb' => 'resellerBackup', 'a.p' => 'receipts', 'a.pv' => 'receipt', 'a.pa' => 'approve', 'a.pr' => 'askReject', 'a.prc' => 'cancelReject', 'a.prx' => 'reject', 'a.u' => 'askUser', 'a.uv' => 'user', 'a.ov' => 'order', 'a.sv' => 'server',
                'a.t' => 'tickets', 'a.tv' => 'ticket', 'a.tr' => 'askTicketReply', 'a.tc' => 'closeTicket', 'a.tq' => 'canned', 'a.qa' => 'approveRequest', 'a.qr' => 'rejectRequest', 'a.bc' => 'askBroadcast', 'a.bs' => 'broadcastSegment', 'a.bt' => 'broadcastTest', 'a.bg' => 'broadcastSend',
            ])
            ->states(AdminHandler::class, ['admin_reject' => 'rejectTyped', 'admin_user' => 'userTyped', 'admin_ticket' => 'ticketReplyTyped', 'admin_broadcast' => 'broadcastTyped'])
            ->callbacks(AdminResourceHandler::class, [
                'a.m' => 'menu', 'a.r' => 'list', 'a.rq' => 'askSearch', 'a.rv' => 'view', 'a.rt' => 'toggle', 'a.rc' => 'duplicate', 'a.rd' => 'askDelete', 'a.rx' => 'delete', 'a.re' => 'fields', 'a.rf' => 'editField', 'a.rs' => 'pickOption', 'a.ri' => 'inbounds', 'a.rn' => 'create', 'a.ra' => 'action',
                'a.fo' => 'formOption', 'a.fs' => 'formSkip', 'a.fy' => 'formSubmit',
            ])
            ->states(AdminResourceHandler::class, ['admin_list' => 'searchTyped', 'admin_field' => 'fieldTyped', 'admin_form' => 'formTyped']);

        $router->command('start', MenuService::class, 'home')->command('menu', MenuService::class, 'home')->command('services', ServiceHandler::class, 'index')->command('wallet', WalletHandler::class, 'open')
            ->command('shop', ShopHandler::class, 'open')->command('support', TicketHandler::class, 'index')->command('help', AccountHandler::class, 'help');

        foreach ([
            'shop' => ['خرید سرویس', '🛍', 'shop'], 'test' => ['سرویس تست', '🎁', 'test'], 'services' => ['سرویس‌های من', '📡', 's'], 'wallet' => ['کیف پول', '💰', 'w'], 'help' => ['آموزش اتصال', '🎓', 'h'], 'support' => ['پشتیبانی', '💬', 't'], 'profile' => ['حساب من', '👤', 'me'],
            'referral' => ['دعوت از دوستان', '👥', 'ref'], 'rewards' => ['جایزه‌ها', '🎉', 'cp'], 'wheel' => ['گردونه شانس', '🎡', 'cpw'], 'gift' => ['کد هدیه', '🎟', 'gift'], 'reseller' => ['نمایندگی', '🤝', 'rs'], 'faq' => ['سؤالات متداول', '❓', 'q'], 'terms' => ['قوانین', '📜', 'terms'],
        ] as $key => [$label, $emoji, $callback]) {
            $router->action($key, $label, $emoji, $callback);
        }
    }
}
