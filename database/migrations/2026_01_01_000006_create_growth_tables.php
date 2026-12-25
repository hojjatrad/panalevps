<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** نمایندگان، پشتیبانی، پیام همگانی، کمپین‌ها و لینک‌های تبلیغاتی. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reseller_tiers', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 60);
            $t->string('emoji', 16)->nullable();
            $t->string('color', 9)->default('#f59e0b');
            $t->decimal('discount_percent', 5, 2)->default(0)->comment('تخفیف روی قیمت پایه');
            $t->decimal('commission_percent', 5, 2)->default(0)->comment('پورسانت از فروش زیرنماینده');
            $t->unsignedBigInteger('min_sales')->default(0)->comment('فروش ۳۰ روز برای ارتقای خودکار، تومان');
            $t->unsignedInteger('max_services')->nullable();
            $t->unsignedInteger('sort')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('resellers', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('user_id')->unique()->comment('حساب نماینده در ربات اصلی؛ کیف پول عمده همین حساب است')->constrained()->cascadeOnDelete();
            $t->foreignId('tier_id')->nullable()->constrained('reseller_tiers')->nullOnDelete();
            $t->foreignId('parent_id')->nullable()->constrained('resellers')->nullOnDelete();
            $t->foreignId('admin_id')->nullable()->comment('ورود پنل نماینده')->constrained('admins')->nullOnDelete();
            $t->string('title', 80);
            $t->string('billing', 12)->default('prepaid')->comment('prepaid یا postpaid');
            $t->boolean('auto_tier')->default(true);
            $t->json('server_ids')->nullable()->comment('خالی یعنی همه سرورها');
            $t->unsignedInteger('max_services')->nullable();
            $t->unsignedBigInteger('max_volume_bytes')->nullable();
            $t->boolean('can_have_bot')->default(true);
            $t->boolean('can_have_sub')->default(false);
            $t->text('note')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('reseller_requests', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->json('answers');
            $t->string('status', 12)->default('pending')->index();
            $t->string('reply', 500)->nullable();
            $t->unsignedBigInteger('reviewed_by')->nullable();
            $t->timestamps();
        });
        Schema::create('reseller_invoices', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('reseller_id')->constrained()->cascadeOnDelete();
            $t->string('title', 120);
            $t->unsignedBigInteger('amount');
            $t->unsignedBigInteger('paid_amount')->default(0);
            $t->timestamp('due_at')->nullable()->index();
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
        });
        Schema::create('ticket_departments', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('name', 60);
            $t->string('emoji', 16)->nullable();
            $t->unsignedInteger('sort')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('tickets', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('department_id')->nullable()->constrained('ticket_departments')->nullOnDelete();
            $t->foreignId('service_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedBigInteger('assigned_to')->nullable()->index();
            $t->string('subject', 150);
            $t->string('priority', 10)->default('normal');
            $t->string('status', 12)->default('open')->index()->comment('open، answered، waiting یا closed');
            $t->unsignedTinyInteger('rating')->nullable();
            $t->bigInteger('admin_message_id')->nullable();
            $t->timestamp('last_reply_at')->nullable()->index();
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('ticket_messages', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('ticket_id')->constrained()->cascadeOnDelete();
            $t->string('sender', 10)->comment('user، admin یا system');
            $t->unsignedBigInteger('admin_id')->nullable();
            $t->string('sender_name', 100)->nullable();
            $t->text('body')->nullable();
            $t->string('file_type', 12)->nullable();
            $t->string('file_id', 300)->nullable();
            $t->string('file_path', 300)->nullable();
            $t->boolean('is_internal')->default(false)->comment('یادداشت داخلی تیم');
            $t->timestamp('created_at');
        });
        Schema::create('canned_replies', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('department_id')->nullable()->constrained('ticket_departments')->nullOnDelete();
            $t->string('title', 80);
            $t->text('body');
            $t->unsignedInteger('sort')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('broadcasts', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('title', 100);
            $t->text('body');
            $t->string('media_type', 10)->nullable();
            $t->string('media', 300)->nullable();
            $t->json('buttons')->nullable();
            $t->json('filters')->nullable();
            $t->unsignedSmallInteger('per_second')->default(20);
            $t->boolean('pin')->default(false);
            $t->string('status', 12)->default('draft')->index()->comment('draft، scheduled، running، paused، done یا cancelled');
            $t->unsignedBigInteger('cursor')->default(0)->comment('آخرین شناسه کاربر پردازش‌شده');
            $t->unsignedInteger('total')->default(0);
            $t->unsignedInteger('sent')->default(0);
            $t->unsignedInteger('failed')->default(0);
            $t->unsignedInteger('blocked')->default(0);
            $t->timestamp('scheduled_at')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('tracking_links', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->string('code', 24)->unique();
            $t->unsignedBigInteger('cost')->default(0)->comment('هزینه تبلیغ، تومان');
            $t->unsignedInteger('clicks')->default(0);
            $t->unsignedInteger('joins')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('campaigns', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->string('type', 20)->index()->comment('wheel، join_reward، lottery، cashback یا welcome');
            $t->text('description')->nullable();
            $t->json('config');
            $t->unsignedBigInteger('budget')->nullable()->comment('سقف کل جایزه، تومان');
            $t->unsignedBigInteger('spent')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamp('active_from')->nullable();
            $t->timestamp('active_until')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('campaign_entries', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('entry_key', 60)->comment('کلید یکتا، مثلاً روز یا کانال');
            $t->string('result', 120)->nullable();
            $t->unsignedBigInteger('amount')->default(0);
            $t->unsignedTinyInteger('prize_index')->nullable()->comment('جای جایزه روی گردونه');
            $t->boolean('is_winner')->default(false);
            $t->timestamp('created_at')->index();
            $t->unique(['campaign_id', 'user_id', 'entry_key']);
        });
        Schema::create('notices', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('title', 120);
            $t->text('body');
            $t->string('level', 10)->default('info');
            $t->boolean('is_active')->default(true);
            $t->timestamp('active_from')->nullable();
            $t->timestamp('active_until')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
    }

    public function down(): void
    {
        foreach (['notices', 'campaign_entries', 'campaigns', 'tracking_links', 'broadcasts', 'canned_replies', 'ticket_messages', 'tickets', 'ticket_departments', 'reseller_invoices', 'reseller_requests', 'resellers', 'reseller_tiers'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
