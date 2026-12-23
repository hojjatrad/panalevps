<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\TxType;
use App\Exceptions\InsufficientBalance;
use App\Exceptions\ShopException;
use App\Models\WalletTransaction;
use App\Services\WalletService;
use LogicException;
use Tests\TestCase;

final class WalletTest extends TestCase
{
    public function test_same_key_is_applied_only_once(): void
    {
        $user = $this->user();
        $wallet = app(WalletService::class);
        $wallet->apply($user, TxType::Deposit, 50000, 'شارژ', 'payment:1');
        $wallet->apply($user, TxType::Deposit, 50000, 'شارژ', 'payment:1');
        $this->assertSame(50000, $user->balance);
        $this->assertSame(50000, $user->fresh()->balance);
        $this->assertSame(1, WalletTransaction::query()->count());
    }

    public function test_balance_never_goes_below_credit_limit(): void
    {
        $user = $this->user(null, ['credit_limit' => 20000]);
        $wallet = app(WalletService::class);
        $wallet->apply($user, TxType::Purchase, -15000, 'خرید');
        $this->assertSame(-15000, $user->balance);
        try {
            $wallet->apply($user, TxType::Purchase, -10000, 'خرید');
            $this->fail('باید خطا می‌داد');
        } catch (InsufficientBalance $e) {
            $this->assertSame(5000, $e->missing);
        }
        $this->assertSame(-15000, $user->fresh()->balance);
    }

    public function test_ledger_sum_always_equals_balance(): void
    {
        $user = $this->user();
        $wallet = app(WalletService::class);
        foreach ([100000, -30000, 5000, -75000] as $i => $amount) {
            $wallet->apply($user, $amount > 0 ? TxType::Deposit : TxType::Purchase, $amount, 'x', "k{$i}");
        }
        $this->assertSame($user->fresh()->balance, (int) WalletTransaction::query()->where('user_id', $user->id)->sum('amount'));
        $this->assertSame(0, $user->balance);
    }

    public function test_transfer_moves_money_and_cannot_use_credit(): void
    {
        $bot = $this->bot();
        [$a, $b] = [$this->user($bot, ['credit_limit' => 999999]), $this->user($bot)];
        $wallet = app(WalletService::class);
        $wallet->apply($a, TxType::Deposit, 10000, 'x');
        $wallet->transfer($a, $b, 4000, 't1');
        $wallet->transfer($a, $b, 4000, 't1'); // دوباره زدن دکمه
        $this->assertSame([6000, 4000], [$a->fresh()->balance, $b->fresh()->balance]);
        $this->expectException(InsufficientBalance::class);
        $wallet->transfer($a->fresh(), $b, 7000, 't2');
    }

    public function test_transfer_between_different_bots_is_rejected(): void
    {
        $a = $this->user($this->bot(), ['balance' => 50000]);
        $b = $this->user($this->bot());
        $this->expectException(ShopException::class);
        app(WalletService::class)->transfer($a, $b, 5000, 't');
    }

    public function test_ledger_rows_cannot_be_edited(): void
    {
        $tx = app(WalletService::class)->apply($this->user(), TxType::Deposit, 1000, 'x');
        $this->expectException(LogicException::class);
        $tx->update(['amount' => 999999]);
    }
}
