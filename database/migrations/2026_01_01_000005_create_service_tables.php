<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('services', function (Blueprint $t): void {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->foreignId('bot_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('server_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedBigInteger('reseller_id')->nullable()->index();
            $t->string('name', 80);
            $t->string('panel_username', 80)->index();
            $t->string('panel_id', 120)->nullable()->comment('شناسه کاربر در پنل VPN');
            $t->string('sub_token', 48)->unique();
            $t->unsignedBigInteger('volume_bytes')->default(0);
            $t->unsignedBigInteger('used_bytes')->default(0);
            $t->unsignedInteger('days')->default(0);
            $t->unsignedSmallInteger('device_limit')->default(0);
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('expires_at')->nullable()->index();
            $t->string('status', 12)->index();
            $t->boolean('is_active')->default(true);
            $t->string('disabled_by', 10)->nullable()->comment('user، admin یا system');
            $t->boolean('auto_renew')->default(false);
            $t->boolean('is_test')->default(false);
            $t->longText('links')->nullable()->comment('رمزنگاری‌شده');
            $t->longText('secrets')->nullable()->comment('رمزنگاری‌شده؛ UUID و رمزهای کاربر در پنل VPN');
            $t->string('upstream_url', 500)->nullable();
            $t->json('inbounds')->nullable();
            $t->json('meta')->nullable();
            $t->json('notices')->nullable()->comment('یادآورهای ارسال‌شده در این دوره');
            $t->unsignedBigInteger('price_paid')->default(0);
            $t->timestamp('online_at')->nullable();
            $t->timestamp('synced_at')->nullable()->index();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['user_id', 'status']);
            $t->index(['server_id', 'status']);
        });
        Schema::create('service_events', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('service_id')->constrained()->cascadeOnDelete();
            $t->string('type', 30);
            $t->string('actor', 60)->nullable();
            $t->json('meta')->nullable();
            $t->timestamp('created_at');
        });
        Schema::create('app_accounts', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('service_id')->nullable()->comment('خالی یعنی حساب واحد برای همه سرویس‌ها')->constrained()->cascadeOnDelete();
            $t->string('username', 40)->unique();
            $t->string('password');
            $t->text('password_encrypted')->nullable();
            $t->unsignedSmallInteger('max_devices')->default(2);
            $t->boolean('is_active')->default(true);
            $t->unsignedSmallInteger('failed_attempts')->default(0);
            $t->timestamp('locked_until')->nullable();
            $t->timestamp('last_login_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('app_devices', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('app_account_id')->constrained()->cascadeOnDelete();
            $t->string('device_id', 120);
            $t->string('name', 100)->nullable();
            $t->string('platform', 20)->nullable();
            $t->string('app_version', 20)->nullable();
            $t->char('access_hash', 64)->nullable()->unique();
            $t->char('refresh_hash', 64)->nullable()->unique();
            $t->char('previous_refresh_hash', 64)->nullable()->index();
            $t->timestamp('access_expires_at')->nullable();
            $t->timestamp('refresh_expires_at')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('last_seen_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
            $t->unique(['app_account_id', 'device_id']);
        });
        Schema::create('app_login_logs', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('app_account_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('username', 60);
            $t->boolean('success');
            $t->string('reason', 60)->nullable();
            $t->string('ip', 45)->nullable();
            $t->string('user_agent', 200)->nullable();
            $t->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        foreach (['app_login_logs', 'app_devices', 'app_accounts', 'service_events', 'services'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
