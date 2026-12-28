<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reservations', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('order_id')->unique()->constrained()->cascadeOnDelete()->comment('سفارش پرداخت‌شده رزرو');
            $t->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('after_service_id')->nullable()->constrained('services')->nullOnDelete()->comment('سرویسی که بعد از پایانش این سرویس شروع می‌شود');
            $t->foreignId('service_id')->nullable()->constrained('services')->nullOnDelete()->comment('سرویس ساخته‌شده بعد از فعال شدن');
            $t->string('status', 20)->default('waiting')->index();
            $t->unsignedInteger('attempts')->default(0);
            $t->unsignedTinyInteger('reminders')->default(0);
            $t->timestamp('last_reminded_at')->nullable();
            $t->string('last_error', 480)->nullable();
            $t->timestamp('activated_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reservations');
    }
};
