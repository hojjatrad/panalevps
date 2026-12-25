<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cache', function (Blueprint $t): void {
            $t->string('key')->primary();
            $t->mediumText('value');
            $t->integer('expiration')->index();
        });
        Schema::create('cache_locks', function (Blueprint $t): void {
            $t->string('key')->primary();
            $t->string('owner');
            $t->integer('expiration')->index();
        });
        Schema::create('jobs', function (Blueprint $t): void {
            $t->id();
            $t->string('queue')->index();
            $t->longText('payload');
            $t->unsignedTinyInteger('attempts');
            $t->unsignedInteger('reserved_at')->nullable();
            $t->unsignedInteger('available_at');
            $t->unsignedInteger('created_at');
        });
        Schema::create('failed_jobs', function (Blueprint $t): void {
            $t->id();
            $t->string('uuid')->unique();
            $t->text('connection');
            $t->text('queue');
            $t->longText('payload');
            $t->longText('exception');
            $t->timestamp('failed_at')->useCurrent();
        });
        Schema::create('settings', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('bot_id')->default(0)->comment('صفر یعنی تنظیم سراسری');
            $t->string('key', 120);
            $t->longText('value')->nullable();
            $t->boolean('is_encrypted')->default(false);
            $t->timestamps();
            $t->unique(['bot_id', 'key']);
        });
        Schema::create('roles', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 60);
            $t->string('slug', 60)->unique();
            $t->json('permissions');
            $t->boolean('is_system')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('admins', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('role_id')->constrained('roles')->restrictOnDelete();
            $t->string('name', 80);
            $t->string('email', 120)->unique();
            $t->string('password');
            $t->bigInteger('telegram_id')->nullable()->index();
            $t->json('bot_ids')->nullable()->comment('خالی یعنی دسترسی به همه ربات‌ها');
            $t->json('allowed_ips')->nullable();
            $t->text('two_factor_secret')->nullable();
            $t->text('two_factor_recovery')->nullable();
            $t->unsignedBigInteger('two_factor_counter')->default(0);
            $t->timestamp('two_factor_at')->nullable();
            $t->json('preferences')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamp('last_login_at')->nullable();
            $t->string('last_login_ip', 45)->nullable();
            $t->rememberToken();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('activity_logs', function (Blueprint $t): void {
            $t->id();
            $t->string('actor_type', 40)->nullable();
            $t->unsignedBigInteger('actor_id')->nullable();
            $t->string('actor_name', 120)->nullable();
            $t->string('action', 60)->index();
            $t->string('subject_type', 60)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->string('subject_label', 160)->nullable();
            $t->json('before')->nullable();
            $t->json('after')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at')->index();
            $t->index(['subject_type', 'subject_id']);
            $t->index(['actor_type', 'actor_id']);
        });
        Schema::create('api_keys', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 80);
            $t->string('prefix', 12);
            $t->char('token_hash', 64)->unique();
            $t->unsignedBigInteger('bot_id')->nullable()->index()->comment('خالی یعنی همه ربات‌ها');
            $t->unsignedBigInteger('user_id')->nullable()->index()->comment('اگر پر باشد خرید از کیف پول همین نماینده کم می‌شود');
            $t->json('abilities')->nullable();
            $t->json('allowed_ips')->nullable();
            $t->unsignedInteger('rate_limit')->default(60);
            $t->boolean('is_active')->default(true);
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('webhook_endpoints', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('bot_id')->nullable()->index()->comment('خالی یعنی همه ربات‌ها');
            $t->string('name', 80);
            $t->string('url', 500);
            $t->text('secret');
            $t->json('events');
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('failures')->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('webhook_deliveries', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('webhook_endpoint_id')->constrained()->cascadeOnDelete();
            $t->uuid('uuid')->unique();
            $t->string('event', 60);
            $t->json('payload');
            $t->unsignedSmallInteger('status_code')->nullable();
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->text('error')->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->timestamps();
        });
        Schema::create('backups', function (Blueprint $t): void {
            $t->id();
            $t->string('file', 200);
            $t->string('type', 20)->default('manual');
            $t->unsignedBigInteger('size')->default(0);
            $t->char('checksum', 64)->nullable();
            $t->json('meta')->nullable();
            $t->timestamps();
        });
        Schema::create('system_updates', function (Blueprint $t): void {
            $t->id();
            $t->string('from_version', 30);
            $t->string('to_version', 30);
            $t->string('status', 20);
            $t->string('backup_file', 200)->nullable();
            $t->longText('log')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['system_updates', 'backups', 'webhook_deliveries', 'webhook_endpoints', 'api_keys', 'activity_logs', 'admins', 'roles', 'settings', 'failed_jobs', 'jobs', 'cache_locks', 'cache'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
