<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bots', function (Blueprint $t): void {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->string('name', 80);
            $t->string('username', 64)->nullable()->index();
            $t->bigInteger('telegram_id')->nullable();
            $t->text('token')->comment('رمزنگاری‌شده');
            $t->char('token_hash', 64)->unique();
            $t->string('webhook_secret', 64);
            $t->string('type', 20)->default('main')->comment('main، branch یا reseller');
            $t->unsignedBigInteger('reseller_id')->nullable()->index();
            $t->string('locale', 5)->default('fa');
            $t->string('logo', 200)->nullable();
            $t->string('color', 9)->default('#6366f1');
            $t->string('description', 500)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamp('webhook_set_at')->nullable();
            $t->timestamp('last_update_at')->nullable();
            $t->unsignedInteger('sort')->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('users', function (Blueprint $t): void {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('bot_id')->constrained()->cascadeOnDelete();
            $t->bigInteger('telegram_id')->nullable()->comment('خالی یعنی مشتری سایت که هنوز ربات را باز نکرده');
            $t->string('external_id', 100)->nullable()->comment('شناسه مشتری در سایت یا سیستم دیگر');
            $t->string('username', 64)->nullable()->index();
            $t->string('first_name', 120)->nullable();
            $t->string('last_name', 120)->nullable();
            $t->string('phone', 20)->nullable()->index();
            $t->timestamp('phone_verified_at')->nullable();
            $t->string('locale', 5)->default('fa');
            $t->bigInteger('balance')->default(0)->comment('تومان');
            $t->unsignedBigInteger('credit_limit')->default(0)->comment('سقف بدهی مجاز');
            $t->unsignedInteger('points')->default(0);
            $t->string('referral_code', 16);
            $t->foreignId('referrer_id')->nullable()->constrained('users')->nullOnDelete();
            $t->unsignedBigInteger('tracking_link_id')->nullable()->index();
            $t->boolean('is_active')->default(true)->comment('غیرفعال یعنی مسدود');
            $t->string('block_reason', 200)->nullable();
            $t->boolean('has_blocked_bot')->default(false);
            $t->json('state')->nullable()->comment('مرحله فعلی گفتگو');
            $t->json('notify')->nullable();
            $t->json('tags')->nullable();
            $t->text('note')->nullable();
            $t->timestamp('test_used_at')->nullable();
            $t->timestamp('captcha_passed_at')->nullable();
            $t->timestamp('last_seen_at')->nullable()->index();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['bot_id', 'telegram_id']);
            $t->unique(['bot_id', 'external_id']);
            $t->unique(['bot_id', 'referral_code']);
        });
        Schema::create('wallet_transactions', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('bot_id')->constrained()->cascadeOnDelete();
            $t->string('type', 30)->index();
            $t->bigInteger('amount')->comment('مثبت واریز، منفی برداشت');
            $t->bigInteger('balance_after');
            $t->string('description', 250)->nullable();
            $t->string('reference_type', 40)->nullable();
            $t->unsignedBigInteger('reference_id')->nullable();
            $t->string('idempotency_key', 120)->nullable()->unique();
            $t->json('meta')->nullable();
            $t->timestamp('created_at')->index();
            $t->index(['reference_type', 'reference_id']);
            $t->index(['user_id', 'id']);
        });
        Schema::create('bot_buttons', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('parent_id')->nullable()->constrained('bot_buttons')->cascadeOnDelete();
            $t->string('key', 60)->nullable()->comment('کلید دکمه‌های پیش‌فرض سیستم');
            $t->string('keyboard', 10)->default('inline')->comment('inline یا reply');
            $t->string('text', 80);
            $t->string('emoji', 16)->nullable();
            $t->string('style', 12)->nullable()->comment('primary، success یا danger');
            $t->string('action', 20)->default('system');
            $t->json('payload')->nullable();
            $t->unsignedInteger('row')->default(0);
            $t->unsignedInteger('sort')->default(0);
            $t->json('conditions')->nullable();
            $t->boolean('is_system')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamp('active_from')->nullable();
            $t->timestamp('active_until')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['bot_id', 'parent_id', 'is_active']);
        });
        Schema::create('bot_texts', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('bot_id')->default(0)->comment('صفر یعنی همه ربات‌ها');
            $t->string('locale', 5)->default('fa');
            $t->string('key', 120);
            $t->text('value');
            $t->timestamps();
            $t->unique(['bot_id', 'locale', 'key']);
        });
        Schema::create('required_channels', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('title', 100);
            $t->string('chat_id', 64);
            $t->string('invite_link', 200)->nullable();
            $t->unsignedInteger('sort')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('tutorials', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('os', 20)->index();
            $t->string('title', 120);
            $t->text('body')->nullable();
            $t->string('media_type', 10)->nullable();
            $t->string('media', 300)->nullable();
            $t->json('links')->nullable();
            $t->unsignedInteger('sort')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('faqs', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('question', 200);
            $t->text('answer');
            $t->unsignedInteger('sort')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
    }

    public function down(): void
    {
        foreach (['faqs', 'tutorials', 'required_channels', 'bot_texts', 'bot_buttons', 'wallet_transactions', 'users', 'bots'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
