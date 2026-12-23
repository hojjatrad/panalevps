<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Client;

use App\Exceptions\ApiException;
use App\Http\Presenters\ClientPresenter;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\WalletTransaction;
use App\Repositories\PaymentRepository;
use App\Repositories\UserRepository;
use App\Services\Marketing\GiftCardService;
use App\Services\Marketing\LoyaltyService;
use App\Services\Orders\Checkout;
use App\Services\Orders\PaymentService;
use App\Services\Security\ClientSession;
use App\Services\WalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/** کیف پول و پرداخت‌ها. */
final class WalletController
{
    private const PER_PAGE = 20;

    public function __construct(private readonly ClientPresenter $present, private readonly PaymentRepository $rows, private readonly PaymentService $payments) {}

    public function show(ClientSession $session, LoyaltyService $loyalty): JsonResponse
    {
        $user = $session->user;

        return response()->json([
            'balance' => $user->balance, 'credit' => $user->credit_limit,
            'points' => setting('loyalty.enabled', false) ? ['count' => $user->points, 'value' => $loyalty->value($user->points), 'min' => (int) setting('loyalty.min', 100)] : null,
            'open_payments' => $this->rows->open($user)->load('method')->map(fn (Payment $p): array => $this->present->payment($p)),
        ]);
    }

    public function transactions(Request $request, ClientSession $session, UserRepository $users): JsonResponse
    {
        $page = max(1, $request->integer('page', 1));
        $rows = $users->transactions($session->user, $page, self::PER_PAGE);

        return response()->json(['transactions' => $rows->take(self::PER_PAGE)->map(fn (WalletTransaction $t): array => ClientPresenter::transaction($t)), 'page' => $page, 'more' => $rows->count() > self::PER_PAGE]);
    }

    /** روش‌های پرداخت برای یک مبلغ. */
    public function methods(Request $request, ClientSession $session): JsonResponse
    {
        $amount = (int) $request->validate(['amount' => ['required', 'integer', 'min:1']], [], ['amount' => 'مبلغ'])['amount'];
        Checkout::assertAmount($amount);

        return response()->json(['methods' => $this->payments->methodsFor($session->user, $amount)->map(fn (PaymentMethod $m): array => ClientPresenter::method($m, $amount))]);
    }

    public function topUp(Request $request, ClientSession $session, Checkout $checkout): JsonResponse
    {
        $data = $request->validate(['amount' => ['required', 'integer', 'min:1'], 'method_id' => ['required', 'integer']], [], ['amount' => 'مبلغ', 'method_id' => 'روش پرداخت']);
        [$payment] = $checkout->topUp($session->user, (int) $data['amount'], (int) $data['method_id']);

        return response()->json(['payment' => $this->present->payment($payment)], 201);
    }

    public function gift(Request $request, ClientSession $session, GiftCardService $gifts): JsonResponse
    {
        $amount = $gifts->redeem($session->user, $request->validate(['code' => ['required', 'string', 'max:40']], [], ['code' => 'کد هدیه'])['code']);

        return response()->json(['amount' => $amount, 'balance' => $session->user->balance]);
    }

    public function points(ClientSession $session, LoyaltyService $loyalty): JsonResponse
    {
        return response()->json(['amount' => $loyalty->convert($session->user), 'balance' => $session->user->balance]);
    }

    /** key را برنامه می‌سازد تا ارسال دوباره همان درخواست، دو انتقال نسازد. */
    public function transfer(Request $request, ClientSession $session, UserRepository $users, WalletService $wallet): JsonResponse
    {
        $data = $request->validate(['to' => ['required', 'string', 'max:64'], 'amount' => ['required', 'integer', 'min:1'], 'key' => ['required', 'string', 'alpha_dash', 'min:8', 'max:40']], [], ['to' => 'گیرنده', 'amount' => 'مبلغ']);
        if (! setting('wallet.transfer', false)) {
            throw new ApiException(bt('wallet.transfer_off'), 'disabled');
        }
        $receiver = $users->receiver($session->user, $data['to']) ?? throw new ApiException(bt('wallet.no_receiver'), 'no_receiver');
        $receiver->setRelation('bot', $session->user->bot);
        $wallet->transfer($session->user, $receiver, (int) $data['amount'], "tr:{$session->user->id}:{$data['key']}");

        return response()->json(['balance' => $session->user->balance, 'to' => $receiver->displayName()]);
    }

    public function payment(ClientSession $session, int $id): JsonResponse
    {
        return response()->json(['payment' => $this->present->payment($this->find($session, $id))]);
    }

    /** دکمه «پرداخت کردم»؛ نتیجه از خود درگاه پرسیده می‌شود. */
    public function check(ClientSession $session, int $id): JsonResponse
    {
        $payment = $this->find($session, $id);
        $result = $this->payments->check($payment);

        return $this->answer($session, $payment, $result->message);
    }

    public function receipt(Request $request, ClientSession $session, int $id): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'max:8192']], [], ['file' => 'رسید']);
        $payment = $this->find($session, $id);
        /** @var UploadedFile $file */
        $file = $request->file('file');
        $this->payments->storeReceipt($payment, (string) $file->getContent());

        return $this->answer($session, $payment, bt('payment.in_review'));
    }

    public function txid(Request $request, ClientSession $session, int $id): JsonResponse
    {
        $data = $request->validate(['txid' => ['required', 'string', 'max:300']], [], ['txid' => 'شناسه تراکنش']);
        $payment = $this->find($session, $id);

        return $this->answer($session, $payment, $this->payments->submitTxid($payment, $data['txid'])->message);
    }

    public function cancel(ClientSession $session, int $id): JsonResponse
    {
        $payment = $this->find($session, $id);
        $this->payments->cancel($payment);

        return $this->answer($session, $payment);
    }

    private function answer(ClientSession $session, Payment $payment, string $message = ''): JsonResponse
    {
        return response()->json(['payment' => $this->present->payment($payment->refresh(), $message !== '' ? $message : null), 'balance' => $session->isOwner() ? (int) $session->user->fresh()?->balance : null]);
    }

    /** حساب یک سرویس فقط پرداخت‌های همان سرویس را می‌بیند. */
    private function find(ClientSession $session, int $id): Payment
    {
        $payment = $this->rows->own($session->user, $id);
        if ($payment === null || (! $session->isOwner() && ($payment->order === null || $payment->order->service_id !== $session->account?->service_id))) {
            throw ApiException::notFound('این پرداخت');
        }

        return $payment;
    }
}
