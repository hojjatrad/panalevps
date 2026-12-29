<?php

declare(strict_types=1);

use App\Panel\Resources as R;

/** موجودیت‌های پنل به ترتیب نمایش؛ ماژول‌ها می‌توانند موارد خودشان را اضافه کنند. */
return [
    R\UserResource::class, R\ServiceResource::class, R\AppAccountResource::class, R\OrderResource::class, R\PaymentResource::class, R\TransactionResource::class,
    R\ProductResource::class, R\CategoryResource::class, R\ProductClassResource::class, R\ResellerOfferResource::class, R\BrandResource::class, R\ProductPriceResource::class, R\StockItemResource::class, R\CouponResource::class, R\GiftCardResource::class,
    R\ServerResource::class, R\InboundResource::class, R\LocationResource::class, R\PaymentMethodResource::class, R\BankCardResource::class, R\CryptoWalletResource::class,
    R\ResellerResource::class, R\ResellerTierResource::class, R\ResellerRequestResource::class, R\ResellerInvoiceResource::class,
    R\BroadcastResource::class, R\CampaignResource::class, R\TrackingLinkResource::class, R\BotButtonResource::class, R\RequiredChannelResource::class, R\TutorialResource::class, R\FaqResource::class, R\NoticeResource::class,
    R\TicketDepartmentResource::class, R\CannedReplyResource::class, R\BotResource::class, R\AdminResource::class, R\RoleResource::class, R\ActivityResource::class, R\ApiKeyResource::class, R\WebhookEndpointResource::class,
];
