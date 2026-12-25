<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coupons', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->nullable()->comment('اختصاصی برای یک کاربر')->constrained()->cascadeOnDelete();
            $t->string('code', 40)->index();
            $t->string('type', 10)->default('percent');
            $t->unsignedBigInteger('value');
            $t->unsignedBigInteger('max_discount')->nullable();
            $t->unsignedBigInteger('min_order')->default(0);
            $t->unsignedInteger('usage_limit')->nullable();
            $t->unsignedInteger('per_user_limit')->default(1);
            $t->unsignedInteger('used_count')->default(0);
            $t->json('product_ids')->nullable();
            $t->boolean('first_purchase_only')->default(false);
            $t->string('audience', 20)->default('all');
            $t->boolean('is_active')->default(true);
            $t->timestamp('active_from')->nullable();
            $t->timestamp('active_until')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('gift_cards', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('code', 40)->unique();
            $t->unsignedBigInteger('amount')->comment('مبلغ شارژ کیف پول، تومان');
            $t->unsignedInteger('max_uses')->default(1);
            $t->unsignedInteger('used_count')->default(0);
            $t->unsignedBigInteger('purchased_by')->nullable();
            $t->string('note', 200)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamp('active_from')->nullable();
            $t->timestamp('active_until')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('gift_card_redemptions', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('gift_card_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->timestamp('created_at');
            $t->unique(['gift_card_id', 'user_id']);
        });
        Schema::create('orders', function (Blueprint $t): void {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('external_ref', 100)->nullable()->comment('شماره سفارش در سایت فروشنده؛ جلوی ثبت تکراری را می‌گیرد');
            $t->foreignId('bot_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedBigInteger('service_id')->nullable()->index();
            $t->unsignedBigInteger('reseller_id')->nullable()->index();
            $t->string('type', 20)->index();
            $t->string('status', 20)->index();
            $t->unsignedInteger('quantity')->default(1);
            $t->unsignedBigInteger('subtotal');
            $t->unsignedBigInteger('discount')->default(0);
            $t->unsignedBigInteger('total');
            $t->unsignedBigInteger('cost')->default(0);
            $t->foreignId('coupon_id')->nullable()->constrained()->nullOnDelete();
            $t->json('payload')->nullable();
            $t->json('lines')->nullable()->comment('ریز محاسبه قیمت');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->string('error', 500)->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('paid_at')->nullable()->index();
            $t->timestamp('completed_at')->nullable();
            $t->timestamp('reminded_at')->nullable();
            $t->timestamps();
            $t->index(['bot_id', 'status', 'paid_at']);
            $t->unique(['bot_id', 'external_ref']);
        });
        Schema::create('coupon_usages', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('coupon_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('order_id')->unique()->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('amount');
            $t->timestamp('created_at');
        });
        Schema::create('payment_methods', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->nullable()->comment('خالی یعنی همه ربات‌ها')->constrained()->cascadeOnDelete();
            $t->string('gateway', 40)->index();
            $t->string('title', 80);
            $t->string('emoji', 16)->nullable();
            $t->text('config')->nullable()->comment('کلیدهای درگاه، رمزنگاری‌شده');
            $t->unsignedBigInteger('min_amount')->default(0);
            $t->unsignedBigInteger('max_amount')->nullable();
            $t->decimal('fee_percent', 5, 2)->default(0);
            $t->unsignedBigInteger('fee_fixed')->default(0);
            $t->string('audience', 20)->default('all');
            $t->json('product_ids')->nullable();
            $t->text('instructions')->nullable();
            $t->unsignedInteger('sort')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamp('active_from')->nullable();
            $t->timestamp('active_until')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('bank_cards', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('number', 19);
            $t->string('holder', 80);
            $t->string('bank', 40)->nullable();
            $t->string('sheba', 26)->nullable();
            $t->unsignedBigInteger('daily_limit')->nullable()->comment('سقف دریافت روزانه، تومان');
            $t->timestamp('last_used_at')->nullable();
            $t->unsignedInteger('sort')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('crypto_wallets', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('network', 20)->index();
            $t->string('address', 120);
            $t->string('label', 60)->nullable();
            $t->unsignedInteger('sort')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('payments', function (Blueprint $t): void {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('bot_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('payment_method_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('bank_card_id')->nullable()->constrained()->nullOnDelete();
            $t->string('gateway', 40)->index();
            $t->string('status', 20)->index();
            $t->unsignedBigInteger('amount')->comment('مبلغی که به کیف پول می‌نشیند، تومان');
            $t->unsignedBigInteger('fee')->default(0);
            $t->unsignedBigInteger('payable_rial')->comment('مبلغ دقیق قابل پرداخت، ریال');
            $t->string('currency', 12)->default('IRR');
            $t->decimal('crypto_amount', 24, 8)->nullable();
            $t->decimal('rate', 20, 4)->nullable();
            $t->string('authority', 190)->nullable()->index();
            $t->string('reference', 190)->nullable()->comment('کد پیگیری بانک');
            $t->string('txid', 190)->nullable();
            $t->string('receipt', 300)->nullable();
            $t->char('receipt_hash', 64)->nullable()->index();
            $t->json('meta')->nullable();
            $t->string('error', 500)->nullable();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('checked_at')->nullable();
            $t->timestamp('paid_at')->nullable()->index();
            $t->timestamps();
            $t->unique(['gateway', 'txid']);
            $t->index(['gateway', 'status', 'payable_rial']);
        });
        Schema::create('exchange_rates', function (Blueprint $t): void {
            $t->id();
            $t->string('symbol', 12)->unique();
            $t->decimal('toman', 20, 4);
            $t->string('source', 40);
            $t->timestamp('fetched_at');
        });
        Schema::create('bank_sms', function (Blueprint $t): void {
            $t->id();
            $t->char('hash', 64)->unique();
            $t->string('sender', 40)->nullable();
            $t->text('body');
            $t->unsignedBigInteger('amount_rial')->nullable();
            $t->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['bank_sms', 'exchange_rates', 'payments', 'crypto_wallets', 'bank_cards', 'payment_methods', 'coupon_usages', 'orders', 'gift_card_redemptions', 'gift_cards', 'coupons'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
