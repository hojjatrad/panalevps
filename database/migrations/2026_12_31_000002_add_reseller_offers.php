<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * محصول‌های ادمینی که هر نماینده مجاز به فروش آن است، و قیمت فروش نماینده در هر ربات خودش.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('resellers', function (Blueprint $t): void {
            $t->json('granted_product_ids')->nullable();
        });

        Schema::create('reseller_offers', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->constrained('bots')->cascadeOnDelete();
            $t->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $t->unsignedBigInteger('price');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->unique(['bot_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reseller_offers');
        Schema::table('resellers', fn (Blueprint $t) => $t->dropColumn('granted_product_ids'));
    }
};
