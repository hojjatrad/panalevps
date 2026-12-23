<?php

declare(strict_types=1);

namespace Modules\PanelManual;

use App\Models\StockItem;
use App\Panel\Field;
use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\Driver;
use App\Vpn\PanelException;
use Illuminate\Support\Facades\DB;

/** کانفیگ‌های آماده‌ای که مدیر در انبار وارد کرده است. */
final class ManualStock extends Driver
{
    public static function key(): string
    {
        return 'manual';
    }

    public static function label(): string
    {
        return 'انبار دستی کانفیگ';
    }

    public static function color(): string
    {
        return '#78716c';
    }

    public static function authMethods(): array
    {
        return ['none'];
    }

    public static function optionFields(): array
    {
        return [Field::number('low_stock', 'هشدار وقتی موجودی کمتر شد از')->default(5)];
    }

    public function authenticate(): void {}

    public function capabilities(): array
    {
        return ['read' => true, 'list' => false, 'create' => true, 'update' => false, 'toggle' => false, 'delete' => true, 'usage' => false, 'reset' => false, 'subscription' => false, 'links' => true, 'revoke' => false, 'device_limit' => false, 'on_hold' => false];
    }

    public function stats(): array
    {
        return ['version' => null, 'users' => StockItem::query()->where('server_id', $this->server->id)->where('status', 'sold')->count(), 'online' => null];
    }

    public function createUser(UserSpec $spec): PanelUser
    {
        // قفل ردیف تا یک کانفیگ به دو نفر فروخته نشود
        $item = DB::transaction(function () use ($spec): StockItem {
            $serviceId = (int) ($spec->keep['service_id'] ?? 0);
            if ($serviceId > 0 && ($mine = StockItem::query()->where('service_id', $serviceId)->first()) !== null) {
                return $mine; // تلاش دوباره همان سفارش؛ کانفیگ دوم مصرف نمی‌شود
            }
            $item = StockItem::query()->active()->where('status', 'available')->where('product_id', (int) ($spec->keep['product_id'] ?? 0))->orderBy('id')->lockForUpdate()->first()
                ?? throw new PanelException('capacity', 'موجودی انبار این محصول تمام شده است.', 'از بخش انبار، کانفیگ جدید اضافه کنید.');
            $item->forceFill(['status' => 'sold', 'sold_at' => now(), 'server_id' => $this->server->id, 'service_id' => $serviceId ?: null])->save();

            return $item;
        });

        return $this->toUser($item);
    }

    public function getUser(string $id): PanelUser
    {
        return $this->toUser(StockItem::query()->withTrashed()->find((int) $id) ?? throw PanelException::notFound('کانفیگ'));
    }

    public function updateUser(string $id, UserSpec $spec): PanelUser
    {
        throw PanelException::unsupported('تمدید کانفیگ انبار');
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        throw PanelException::unsupported('خاموش کردن کانفیگ انبار');
    }

    public function deleteUser(string $id): void {}

    private function toUser(StockItem $item): PanelUser
    {
        return new PanelUser(id: (string) $item->id, username: 'stock-'.$item->id, links: array_values(array_filter(array_map('trim', preg_split('/\n(?=[a-z0-9]+:\/\/)/i', (string) $item->content) ?: []))));
    }
}
