<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ورودی‌های هر سرور (Inbound، گروه، سرویس یا Squad بسته به نوع پنل) با نام و کلید فروش جدا. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbounds', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('server_id')->constrained()->cascadeOnDelete();
            $t->string('remote_id', 120)->comment('شناسه روی پنل');
            $t->string('name', 120);
            $t->string('protocol', 40)->nullable();
            $t->unsignedInteger('port')->nullable();
            $t->boolean('remote_enabled')->default(true)->comment('وضعیت روی خود پنل');
            $t->timestamp('missing_at')->nullable()->comment('از پنل حذف شده است');
            $t->string('note', 300)->nullable();
            $t->unsignedInteger('sort')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamp('active_from')->nullable();
            $t->timestamp('active_until')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->unique(['server_id', 'remote_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbounds');
    }
};
