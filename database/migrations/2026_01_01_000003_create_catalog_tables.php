<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('brands', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->string('emoji', 16)->nullable();
            $t->string('logo', 200)->nullable();
            $t->string('color', 9)->default('#6366f1');
            $t->text('description')->nullable();
            $this->state($t);
        });
        Schema::create('categories', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('brand_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('parent_id')->nullable()->constrained('categories')->nullOnDelete();
            $t->string('name', 80);
            $t->string('emoji', 16)->nullable();
            $t->string('image', 200)->nullable();
            $t->text('description')->nullable();
            $this->state($t);
        });
        Schema::create('locations', function (Blueprint $t): void {
            $t->id();
            $t->string('name', 60);
            $t->char('country', 2)->nullable();
            $this->state($t);
        });
        Schema::create('servers', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->nullable()->comment('خالی یعنی مشترک بین همه ربات‌ها')->constrained()->nullOnDelete();
            $t->foreignId('location_id')->nullable()->constrained()->nullOnDelete();
            $t->string('name', 80);
            $t->string('driver', 40)->index();
            $t->string('driver_version', 40)->nullable();
            $t->string('base_url', 300)->nullable();
            $t->text('credentials')->nullable()->comment('رمزنگاری‌شده');
            $t->json('capabilities')->nullable();
            $t->json('structure')->nullable();
            $t->json('options')->nullable();
            $t->string('sub_domain', 200)->nullable();
            $t->unsignedInteger('capacity')->nullable()->comment('حداکثر سرویس فعال');
            $t->unsignedInteger('weight')->default(1);
            $t->unsignedBigInteger('monthly_cost')->default(0)->comment('تومان، برای محاسبه سود');
            $t->string('status', 12)->default('unknown');
            $t->unsignedInteger('ping_ms')->nullable();
            $t->unsignedSmallInteger('failures')->default(0);
            $t->string('last_error', 500)->nullable();
            $t->timestamp('checked_at')->nullable();
            $t->boolean('accepts_sales')->default(true);
            $this->state($t);
        });
        Schema::create('products', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('bot_id')->nullable()->constrained()->cascadeOnDelete();
            $t->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $t->string('name', 100);
            $t->string('type', 20)->default('volume')->index();
            $t->unsignedBigInteger('volume_bytes')->default(0)->comment('صفر یعنی نامحدود');
            $t->unsignedInteger('days')->default(0)->comment('صفر یعنی نامحدود');
            $t->unsignedSmallInteger('device_limit')->default(0);
            $t->string('protocol', 40)->nullable();
            $t->unsignedBigInteger('price')->default(0)->comment('تومان');
            $t->decimal('price_usd', 12, 4)->nullable();
            $t->unsignedBigInteger('sale_price')->nullable();
            $t->timestamp('sale_from')->nullable();
            $t->timestamp('sale_until')->nullable();
            $t->unsignedBigInteger('cost')->default(0);
            $t->json('custom')->nullable()->comment('قیمت هر گیگ و روز برای پلن دلخواه');
            $t->json('quantity_discounts')->nullable();
            $t->json('options')->nullable();
            $t->unsignedInteger('stock')->nullable();
            $t->unsignedInteger('sold_count')->default(0);
            $t->unsignedInteger('max_per_user')->nullable();
            $t->string('audience', 20)->default('all');
            $t->text('description')->nullable();
            $t->string('image', 200)->nullable();
            $this->state($t);
        });
        Schema::create('product_server', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->foreignId('server_id')->constrained()->cascadeOnDelete();
            $t->json('inbounds')->nullable();
            $t->unique(['product_id', 'server_id']);
        });
        Schema::create('product_prices', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->foreignId('bot_id')->nullable()->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('tier_id')->nullable()->index();
            $t->unsignedBigInteger('price')->nullable();
            $t->decimal('price_usd', 12, 4)->nullable();
            $t->boolean('is_hidden')->default(false);
            $t->timestamps();
            $t->index(['product_id', 'bot_id', 'tier_id']);
        });
        Schema::create('stock_items', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('product_id')->constrained()->cascadeOnDelete();
            $t->foreignId('server_id')->nullable()->constrained()->nullOnDelete();
            $t->text('content')->comment('رمزنگاری‌شده');
            $t->char('content_hash', 64)->index();
            $t->string('status', 12)->default('available');
            $t->unsignedBigInteger('service_id')->nullable()->index();
            $t->timestamp('sold_at')->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
            $t->index(['product_id', 'status']);
        });
    }

    private function state(Blueprint $t): void
    {
        $t->unsignedInteger('sort')->default(0);
        $t->boolean('is_active')->default(true)->index();
        $t->timestamp('active_from')->nullable();
        $t->timestamp('active_until')->nullable();
        $t->timestamps();
        $t->softDeletes();
    }

    public function down(): void
    {
        foreach (['stock_items', 'product_prices', 'product_server', 'products', 'servers', 'locations', 'categories', 'brands'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
