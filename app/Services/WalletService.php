<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Hooks\Hooks;
use App\Enums\TxType;
use App\Exceptions\InsufficientBalance;
use App\Exceptions\ShopException;
use App\Models\User;
use App\Models\WalletTransaction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** تنها راه تغییر موجودی. هر تغییر یک ردیف در دفتر کل دارد و با کلید یکتا فقط یک بار اعمال می‌شود. */
final class WalletService
{
    public function __construct(private readonly Hooks $hooks) {}

    /** @param array<string,mixed> $meta */
    public function apply(User $user, TxType $type, int $amount, string $description, ?string $key = null, ?Model $reference = null, array $meta = []): WalletTransaction
    {
        [$transaction, $isNew] = DB::transaction(function () use ($user, $type, $amount, $description, $key, $reference, $meta): array {
            // قفل ردیف کاربر؛ دو درخواست همزمان پشت سر هم اجرا می‌شوند
            $locked = User::query()->withTrashed()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if ($key !== null && ($existing = WalletTransaction::query()->where('idempotency_key', $key)->first()) !== null) {
                return [$existing, false];
            }
            $balance = $locked->balance + $amount;
            if ($amount < 0 && $balance < -$locked->credit_limit) {
                throw new InsufficientBalance(-$locked->credit_limit - $balance);
            }
            DB::table('users')->where('id', $locked->id)->update(['balance' => $balance]);

            return [WalletTransaction::query()->create([
                'user_id' => $locked->id, 'bot_id' => $locked->bot_id, 'type' => $type, 'amount' => $amount, 'balance_after' => $balance, 'description' => Str::limit($description, 240), 'idempotency_key' => $key,
                'reference_type' => $reference !== null ? Str::snake(class_basename($reference)) : null, 'reference_id' => $reference?->getKey(), 'meta' => $meta ?: null, 'created_at' => now(),
            ]), true];
        });
        $user->setRawAttributes([...$user->getAttributes(), 'balance' => DB::table('users')->where('id', $user->id)->value('balance')]);
        $user->syncOriginalAttribute('balance');
        if ($isNew) {
            $this->hooks->fire('wallet.changed', $transaction);
        }

        return $transaction;
    }

    public function transfer(User $from, User $to, int $amount, string $key): void
    {
        if ($amount < 1000) {
            throw new ShopException('حداقل مبلغ انتقال ۱٬۰۰۰ تومان است.');
        }
        if ($from->id === $to->id || $from->bot_id !== $to->bot_id) {
            throw new ShopException('انتقال به این کاربر ممکن نیست.');
        }
        if ($from->balance < $amount) {
            throw new InsufficientBalance($amount - $from->balance); // اعتبار نماینده قابل انتقال نیست
        }
        DB::transaction(function () use ($from, $to, $amount, $key): void {
            // قفل به ترتیب شناسه تا انتقال دوطرفه همزمان بن‌بست نسازد
            User::query()->whereKey([$from->id, $to->id])->orderBy('id')->lockForUpdate()->get();
            $this->apply($from, TxType::TransferOut, -$amount, 'انتقال به '.$to->displayName(), "transfer:{$key}:out", $to);
            $this->apply($to, TxType::TransferIn, $amount, 'دریافت از '.$from->displayName(), "transfer:{$key}:in", $from);
        });
    }
}
