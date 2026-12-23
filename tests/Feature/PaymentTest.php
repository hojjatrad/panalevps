<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\ShopException;
use App\Models\BankCard;
use App\Models\Payment;
use App\Models\Service;
use App\Models\WalletTransaction;
use App\Payments\Gateway;
use App\Payments\GatewayException;
use App\Payments\GatewayRegistry;
use App\Payments\PaymentResult;
use App\Payments\PaymentStart;
use App\Services\Orders\OrderService;
use App\Services\Orders\PaymentService;
use Illuminate\Http\Request;
use Tests\TestCase;

final class PaymentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        StubGateway::$result = PaymentResult::paid('REF1', 'TX1');
        StubGateway::$verifies = 0;
        app(GatewayRegistry::class)->register(StubGateway::class, 'tests');
    }

    private function service(): PaymentService
    {
        return app(PaymentService::class);
    }

    public function test_paid_order_is_completed_once_even_with_repeated_callbacks(): void
    {
        $user = $this->user(null, ['balance' => 30000]);
        $order = app(OrderService::class)->buy($user, $this->product());
        [$payment] = $this->service()->start($user, $this->method('stub', ['fee_percent' => 2]), app(OrderService::class)->due($order), $order);
        $this->assertSame([70000, 1400, 714000], [$payment->amount, $payment->fee, $payment->payable_rial]);
        foreach (range(1, 4) as $_) {
            $this->assertSame('paid', $this->service()->check($payment->fresh())->status);
        }
        $this->assertSame(1, StubGateway::$verifies);
        $this->assertSame([OrderStatus::Completed, 0, 1], [$order->fresh()->status, $user->fresh()->balance, Service::query()->count()]);
        $this->assertSame(1, WalletTransaction::query()->where('idempotency_key', "payment:{$payment->id}")->count());
    }

    public function test_one_txid_cannot_pay_two_invoices(): void
    {
        $method = $this->method('stub');
        [$a, $b] = [$this->user(), $this->user()];
        [$first] = $this->service()->start($a, $method, 50000);
        [$second] = $this->service()->start($b, $method, 50000);
        $this->assertSame('paid', $this->service()->check($first)->status);
        $this->assertSame('pending', $this->service()->check($second)->status);
        $this->assertSame([50000, 0], [$a->fresh()->balance, $b->fresh()->balance]);
        $this->assertStringContainsString('duplicate', (string) $second->fresh()->error);
    }

    public function test_late_payment_still_completes_an_expired_order(): void
    {
        $user = $this->user();
        $order = app(OrderService::class)->buy($user, $this->product());
        [$payment] = $this->service()->start($user, $this->method('stub'), 100000, $order);
        $this->travel(2)->hours();
        StubGateway::$result = PaymentResult::pending();
        $this->service()->sweep();
        $this->assertSame([PaymentStatus::Expired, OrderStatus::Expired], [$payment->fresh()->status, $order->fresh()->status]);
        StubGateway::$result = PaymentResult::paid('R', 'LATE');
        $this->service()->check($payment->fresh());
        $this->assertSame(OrderStatus::Completed, $order->fresh()->status);
    }

    public function test_money_stays_in_wallet_when_the_product_is_gone(): void
    {
        $user = $this->user();
        $product = $this->product(['stock' => 1]);
        $order = app(OrderService::class)->buy($user, $product);
        [$payment] = $this->service()->start($user, $this->method('stub'), 100000, $order);
        $product->update(['stock' => 0]);
        $this->service()->check($payment);
        $this->assertSame([100000, OrderStatus::Pending, PaymentStatus::Paid], [$user->fresh()->balance, $order->fresh()->status, $payment->fresh()->status]);
    }

    public function test_failed_start_closes_the_payment(): void
    {
        StubGateway::$result = null;
        try {
            $this->service()->start($this->user(), $this->method('stub'), 50000);
            $this->fail();
        } catch (ShopException $e) {
            $this->assertStringNotContainsString('internal-key', $e->getMessage());
        }
        $this->assertSame(PaymentStatus::Failed, Payment::query()->sole()->status);
    }

    public function test_method_visibility(): void
    {
        $bot = $this->bot();
        $user = $this->user($bot);
        $this->method('stub', ['title' => 'عمومی']);
        $this->method('stub', ['title' => 'کم', 'max_amount' => 20000]);
        $this->method('stub', ['title' => 'نماینده', 'audience' => 'reseller']);
        $this->method('stub', ['title' => 'خاموش', 'is_active' => false]);
        $this->method('stub', ['title' => 'ربات دیگر', 'bot_id' => $this->bot()->id]);
        $this->method('stub', ['title' => 'محصول خاص', 'product_ids' => [7]]);
        $this->method('unknown-gateway', ['title' => 'ماژول خاموش']);
        $titles = fn (...$a) => $this->service()->methodsFor(...$a)->pluck('title')->sort()->values()->all();
        $this->assertSame(['عمومی'], $titles($user, 50000));
        $this->assertSame(['عمومی', 'محصول خاص'], $titles($user, 50000, 7));
    }

    public function test_bank_sms_matches_only_when_unambiguous(): void
    {
        $user = $this->user();
        $card = BankCard::query()->create(['number' => '6037991234567890', 'holder' => 'علی']);
        $make = fn (int $rial): Payment => Payment::query()->create(['bot_id' => $user->bot_id, 'user_id' => $user->id, 'gateway' => 'card', 'status' => PaymentStatus::Pending, 'amount' => 50000, 'payable_rial' => $rial, 'bank_card_id' => $card->id]);
        $make(500370);
        $make(500480);
        $make(500480);
        $this->assertNull($this->service()->matchDeposit(500111));
        $this->assertNull($this->service()->matchDeposit(500480), 'دو پرداخت با یک مبلغ: تصمیم با مدیر');
        $this->assertNotNull($this->service()->matchDeposit(500370, '7890'));
        $this->assertSame(50000, $user->fresh()->balance);
        $this->assertNull($this->service()->matchDeposit(500370), 'پیامک دوم نباید دوباره شارژ کند');
    }

    public function test_duplicate_receipt_is_flagged_and_reject_is_final(): void
    {
        $method = $this->method('stub');
        $user = $this->user();
        [$a] = $this->service()->start($user, $method, 50000);
        [$b] = $this->service()->start($user, $method, 50000);
        $this->service()->submitReceipt($a, 'r/a.jpg', 'HASH');
        $this->service()->submitReceipt($b, 'r/b.jpg', 'HASH');
        $this->assertFalse($a->fresh()->meta['duplicate_receipt']);
        $this->assertTrue($b->fresh()->meta['duplicate_receipt']);
        $this->service()->reject($b->fresh(), null, 'رسید تکراری');
        $this->service()->approve($a->fresh(), null, 45000);
        $this->assertSame([45000, PaymentStatus::Rejected], [$user->fresh()->balance, $b->fresh()->status]);
        $this->assertSame('failed', $this->service()->check($b->fresh())->status);
        $this->expectException(ShopException::class);
        $this->service()->approve($a->fresh(), null);
    }
}

final class StubGateway extends Gateway
{
    public static ?PaymentResult $result = null;

    public static int $verifies = 0;

    public static function key(): string
    {
        return 'stub';
    }

    public static function label(): string
    {
        return 'آزمایشی';
    }

    public static function fields(): array
    {
        return [];
    }

    public function start(Payment $payment): PaymentStart
    {
        if (self::$result === null) {
            throw new GatewayException('درگاه پاسخ نداد.', 'internal-key=123');
        }

        return PaymentStart::redirect('https://bank.test');
    }

    public function verify(Payment $payment, ?Request $request = null): PaymentResult
    {
        self::$verifies++;

        return self::$result ?? PaymentResult::pending();
    }
}
