<?php

declare(strict_types=1);

namespace App\Panel\Resources;

use App\Exceptions\ShopException;
use App\Models\CryptoWallet;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use Illuminate\Database\Eloquent\Model;

final class CryptoWalletResource extends Resource
{
    public const NETWORKS = ['trc20' => 'USDT روی TRON (TRC20)', 'bep20' => 'USDT روی BNB Chain (BEP20)', 'ton' => 'TON', 'usdt_ton' => 'USDT روی TON'];

    public static function key(): string
    {
        return 'crypto-wallets';
    }

    public static function model(): string
    {
        return CryptoWallet::class;
    }

    public static function label(): string
    {
        return 'کیف پول ارزی';
    }

    public static function plural(): string
    {
        return 'کیف پول‌های ارزی';
    }

    public static function permission(): string
    {
        return 'payments';
    }

    public static function icon(): string
    {
        return 'currency-btc';
    }

    public static function color(): string
    {
        return 'emerald';
    }

    public static function help(): string
    {
        return 'آدرس‌هایی که کاربر مستقیم به آن‌ها رمزارز می‌فرستد. فقط آدرس عمومی لازم است؛ کلید خصوصی را هیچ‌جا وارد نکنید.';
    }

    public static function sortable(): bool
    {
        return true;
    }

    public static function duplicable(): bool
    {
        return false;
    }

    public function fields(?Model $record): array
    {
        return [Field::select('network', 'شبکه', self::NETWORKS)->required(), Field::text('address', 'آدرس')->required()->ltr()->full()->rules('max:120'), Field::text('label', 'نام دلخواه'), $this->botField(), Field::toggle('is_active', 'فعال')->default(true)];
    }

    public function saving(array $data, ?Model $record): array
    {
        $network = (string) ($data['network'] ?? $record?->getAttribute('network'));
        $address = (string) ($data['address'] ?? $record?->getAttribute('address'));
        $valid = match ($network) {
            'trc20' => preg_match('/^T[1-9A-HJ-NP-Za-km-z]{33}$/', $address) === 1, 'bep20' => preg_match('/^0x[0-9a-fA-F]{40}$/', $address) === 1, default => preg_match('/^(?:[EUk0]Q[A-Za-z0-9_\\-]{46}|-?\\d:[0-9a-fA-F]{64})$/', $address) === 1,
        };
        if (! $valid) {
            throw new ShopException('این آدرس برای شبکه انتخاب‌شده معتبر نیست.');
        }

        return $data;
    }

    public function columns(): array
    {
        return [Column::badge('network', 'شبکه', array_map(fn (string $l): array => [$l, 'emerald'], self::NETWORKS)), Column::code('address', 'آدرس'), Column::text('label', 'نام'), $this->botColumn()];
    }

    public function with(): array
    {
        return ['bot'];
    }

    public function search(): array
    {
        return ['address', 'label'];
    }

    public function title(Model $record): string
    {
        return (string) ($record->getAttribute('label') ?: $record->getAttribute('address'));
    }
}
