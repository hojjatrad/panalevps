<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\TxType;
use App\Exceptions\ShopException;
use App\Models\BankCard;
use App\Models\Bot;
use App\Models\CryptoWallet;
use App\Models\ExchangeRate;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Payments\GatewayRegistry;
use App\Payments\PaymentStart;
use App\Services\Orders\OrderService;
use App\Services\Orders\PaymentService;
use App\Services\Payments\BankSmsService;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use phpseclib3\Crypt\RSA;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** هر درگاه با پاسخ‌های شبیه‌سازی‌شده همان درگاه: شروع، تأیید، مبلغ اشتباه و تأیید تکراری. */
final class GatewayTest extends TestCase
{
    private Bot $shop;

    private User $buyer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = $this->bot();
        $this->buyer = $this->user($this->shop, ['phone' => '+989121234567'])->load('bot');
        $this->settings(['rates.mode' => 'manual', 'rates.usdt' => 100000]);
    }

    /**
     * @param  array<string,mixed>  $config
     * @return array{0:Payment,1:PaymentStart}
     */
    private function start(string $gateway, array $config, int $amount = 100000): array
    {
        return app(PaymentService::class)->start($this->buyer, $this->method($gateway, ['config' => $config]), $amount);
    }

    private function assertPaidOnce(Payment $payment, int $amount = 100000): void
    {
        $this->assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        $this->assertSame($amount, $this->buyer->refresh()->balance);
        // کال‌بک، وب‌هوک و کران ممکن است همزمان برسند
        app(PaymentService::class)->check($payment);
        $this->get(route('payment.callback', ['payment' => $payment->uuid]))->assertOk();
        $this->assertSame($amount, $this->buyer->refresh()->balance);
        $this->assertSame(1, WalletTransaction::query()->where('type', TxType::Deposit)->count());
    }

    /**
     * کلید، تنظیمات، پاسخ شروع، آدرس صفحه پرداخت، پارامتر بازگشت، پاسخ تأیید موفق، پاسخ تأیید با مبلغ دیگر (null یعنی درگاه مبلغ را خودش می‌سنجد).
     *
     * @return array<string, array<int, mixed>>
     */
    public static function redirects(): array
    {
        $rial = 1000000;

        return [
            'zarinpal' => ['zarinpal', ['merchant_id' => 'm'], ['*request.json' => ['data' => ['code' => 100, 'authority' => 'A1'], 'errors' => []]], 'https://payment.zarinpal.com/pg/StartPay/A1', ['Authority' => 'A1', 'Status' => 'OK'], ['*verify.json' => ['data' => ['code' => 100, 'ref_id' => 201, 'card_pan' => '6037-99**-****-1234']]], ['*verify.json' => ['data' => [], 'errors' => ['code' => -50]]]],
            'zibal' => ['zibal', ['merchant' => 'zibal'], ['*/v1/request' => ['result' => 100, 'trackId' => 7001]], 'https://gateway.zibal.ir/start/7001', ['trackId' => 7001, 'success' => 1], ['*/v1/verify' => ['result' => 100, 'amount' => $rial, 'refNumber' => 55]], ['*/v1/verify' => ['result' => 100, 'amount' => 10, 'refNumber' => 55]]],
            'zibal-تکراری' => ['zibal', ['merchant' => 'zibal'], ['*/v1/request' => ['result' => 100, 'trackId' => 7001]], 'https://gateway.zibal.ir/start/7001', ['trackId' => 7001], ['*/v1/verify' => ['result' => 201], '*/v1/inquiry' => ['result' => 100, 'status' => 1, 'amount' => $rial, 'refNumber' => 55]], ['*/v1/verify' => ['result' => 201], '*/v1/inquiry' => ['result' => 100, 'status' => 1, 'amount' => 5]]],
            'payping' => ['payping', ['token' => 't'], ['*/v3/pay' => ['paymentCode' => 'PC1']], 'https://api.payping.ir/v3/pay/start/PC1', ['data' => '{"paymentRefId":9911}'], ['*/v3/pay/verify' => ['cardNumber' => '6037']], null],
            'vandar' => ['vandar', ['api_key' => 'k'], ['*/api/v3/send' => ['status' => 1, 'token' => 'TK']], 'https://ipg.vandar.io/v3/TK', ['token' => 'TK', 'payment_status' => 'OK'], ['*/api/v3/verify' => ['status' => 1, 'amount' => '1000000.00', 'transId' => 88]], ['*/api/v3/verify' => ['status' => 1, 'amount' => '5000.00', 'transId' => 88]]],
            'jibit' => ['jibit', ['api_key' => 'k', 'secret_key' => 's'], ['*/tokens' => ['accessToken' => 'AT'], '*/purchases' => ['purchaseId' => 321, 'purchaseIdStr' => '321', 'pspSwitchingUrl' => 'https://napi.jibit.ir/go/321']], 'https://napi.jibit.ir/go/321', ['purchaseId' => 321], ['*/purchases/321/verify' => ['status' => 'SUCCESSFUL']], null],
            'aqayepardakht' => ['aqayepardakht', ['pin' => 'p'], ['*/create' => ['status' => 'success', 'transid' => 'TR9']], 'https://panel.aqayepardakht.ir/startpay/TR9', ['transid' => 'TR9', 'tracking_number' => '777'], ['*/verify' => ['status' => 'success', 'code' => '1']], null],
            'bitpay' => ['bitpay', ['api' => 'a'], ['*gateway-send' => '4455'], 'https://bitpay.ir/payment/gateway-4455-get', ['trans_id' => '99', 'id_get' => '4455'], ['*gateway-result-second' => ['status' => 1, 'amount' => $rial, 'cardNum' => 'x']], ['*gateway-result-second' => ['status' => 1, 'amount' => 1000]]],
            'idpay' => ['idpay', ['api_key' => 'k'], ['*/v1.1/payment' => ['id' => 'ID1', 'link' => 'https://idpay.ir/p/ws/ID1']], 'https://idpay.ir/p/ws/ID1', ['id' => 'ID1'], ['*/v1.1/payment/verify' => ['status' => 100, 'amount' => $rial, 'payment' => ['track_id' => 3]]], ['*/v1.1/payment/verify' => ['status' => 100, 'amount' => 3]]],
            'nextpay' => ['nextpay', ['api_key' => 'k'], ['*gateway/token' => ['code' => -1, 'trans_id' => 'NX']], 'https://nextpay.org/nx/gateway/payment/NX', ['trans_id' => 'NX'], ['*gateway/verify' => ['code' => 0, 'Shaparak_Ref_Id' => '42']], null],
            'sadad' => ['sadad', ['merchant_id' => 'm', 'terminal_id' => 't', 'key' => 'MTIzNDU2Nzg5MDEyMzQ1Njc4OTAxMjM0'], ['*PaymentRequest' => ['ResCode' => 0, 'Token' => 'SDT']], 'https://sadad.shaparak.ir/Purchase?Token=SDT', ['ResCode' => 0, 'token' => 'SDT'], ['*Advice/Verify' => ['ResCode' => 0, 'Amount' => $rial, 'OrderId' => '{order}', 'RetrivalRefNo' => 77]], ['*Advice/Verify' => ['ResCode' => 0, 'Amount' => 9, 'OrderId' => '{order}']]],
            'pasargad' => ['pasargad', ['terminal' => 't', 'username' => 'u', 'password' => 'p'], ['*getToken' => ['resultCode' => 0, 'token' => 'PT'], '*payment/purchase' => ['resultCode' => 0, 'data' => ['urlId' => 'u1', 'url' => 'https://pep.shaparak.ir/dorsa1/u1']]], 'https://pep.shaparak.ir/dorsa1/u1', ['invoiceId' => '{order}'], ['*payment-inquiry' => ['resultCode' => 0, 'data' => ['status' => 0, 'amount' => $rial, 'url' => 'u1']], '*confirm-transactions' => ['resultCode' => 0, 'data' => ['referenceNumber' => 'R1']]], ['*payment-inquiry' => ['resultCode' => 0, 'data' => ['status' => 0, 'amount' => 8, 'url' => 'u1']], '*confirm-transactions' => ['resultCode' => 0]]],
            'novin' => ['novin', ['pin' => 'x'], ['*NormalSale' => ['status' => 0, 'token' => 5566]], 'https://pna.shaparak.ir/mhui/home/index/5566', ['Token' => 5566], ['*Payment/confirm' => ['status' => 0, 'rrn' => 123456]], null],
            'plisio' => ['plisio', ['api_key' => 'k'], ['*invoices/new*' => ['status' => 'success', 'data' => ['txn_id' => 'PL1', 'invoice_url' => 'https://plisio.net/invoice/PL1']]], 'https://plisio.net/invoice/PL1', [], ['*operations/PL1*' => ['data' => ['status' => 'completed', 'source_amount' => '1.00']]], ['*operations/PL1*' => ['data' => ['status' => 'completed', 'source_amount' => '0.10']]]],
            'cryptomus' => ['cryptomus', ['merchant' => 'm', 'api_key' => 'k'], ['*v1/payment' => ['state' => 0, 'result' => ['uuid' => 'CM1', 'url' => 'https://pay.cryptomus.com/pay/CM1']]], 'https://pay.cryptomus.com/pay/CM1', [], ['*payment/info' => ['result' => ['payment_status' => 'paid', 'amount' => '1.00']]], ['*payment/info' => ['result' => ['payment_status' => 'paid', 'amount' => '0.20']]]],
            'heleket' => ['heleket', ['merchant' => 'm', 'api_key' => 'k'], ['*v1/payment' => ['state' => 0, 'result' => ['uuid' => 'HK1', 'url' => 'https://pay.heleket.com/pay/HK1']]], 'https://pay.heleket.com/pay/HK1', [], ['*payment/info' => ['result' => ['payment_status' => 'paid_over', 'amount' => '1.00']]], ['*payment/info' => ['result' => ['payment_status' => 'paid', 'amount' => '0.20']]]],
            'oxapay' => ['oxapay', ['merchant_key' => 'k'], ['*payment/invoice' => ['status' => 200, 'data' => ['track_id' => '900', 'payment_url' => 'https://pay.oxapay.com/900']]], 'https://pay.oxapay.com/900', [], ['*v1/payment/900' => ['data' => ['status' => 'paid', 'amount' => 1]]], ['*v1/payment/900' => ['data' => ['status' => 'paid', 'amount' => 0.5]]]],
            'coinpayments' => ['coinpayments', ['public_key' => 'p', 'private_key' => 's', 'email' => 'a@b.c'], ['*api.php' => ['error' => 'ok', 'result' => ['txn_id' => 'CP1', 'checkout_url' => 'https://www.coinpayments.net/c?id=CP1']]], 'https://www.coinpayments.net/c?id=CP1', [], ['*api.php' => ['error' => 'ok', 'result' => ['status' => 100, 'receivedf' => '1.00', 'amountf' => '1.00']]], 'review'],
        ];
    }

    /**
     * @param  array<string,mixed>  $config
     * @param  array<string,mixed>  $open
     * @param  array<string,mixed>  $back
     * @param  array<string,mixed>  $good
     */
    #[DataProvider('redirects')]
    public function test_redirect_gateway(string $gateway, array $config, array $open, string $url, array $back, array $good, mixed $bad): void
    {
        $fake = function (array $map, ?Payment $payment = null): void {
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake(array_map(fn ($body) => Http::response(is_string($body) ? $body : json_decode(str_replace('{order}', (string) ($payment->meta['bank_order'] ?? ''), (string) json_encode($body)), true)), $map));
        };
        $fake($open);
        [$payment, $start] = $this->start($gateway, $config);
        $this->assertSame(['redirect', $url], [$start->type, $start->url]);
        $this->assertNotNull($payment->refresh()->authority);
        Http::assertSent(fn (Request $r): bool => str_contains($r->body().$r->url(), str_replace('/', '\/', '/pay/'.$payment->uuid)) || str_contains(urldecode($r->body().$r->url()), '/pay/'.$payment->uuid));

        // هنوز پرداختی انجام نشده: پول نمی‌نشیند
        $fake(['*' => ['status' => 'waiting', 'result' => 202, 'error' => 'ok']]);
        $this->call('GET', route('payment.callback', ['payment' => $payment->uuid]), [])->assertOk();
        $this->assertSame(0, $this->buyer->refresh()->balance);

        $back = array_map(fn ($v) => $v === '{order}' ? (string) $payment->refresh()->meta['bank_order'] : $v, $back);
        if (is_array($bad)) {
            // پرداخت با مبلغ دیگر پذیرفته نمی‌شود
            $fake($bad, $payment);
            $this->call('GET', route('payment.callback', ['payment' => $payment->uuid]), $back)->assertOk();
            $this->assertNotSame(PaymentStatus::Paid, $payment->refresh()->status);
            $this->assertSame(0, $this->buyer->refresh()->balance);
        }
        $fake($good, $payment);
        $this->call('GET', route('payment.callback', ['payment' => $payment->uuid]), $back)->assertOk()->assertSee('پرداخت موفق');
        $this->assertPaidOnce($payment);
    }

    public function test_every_gateway_has_a_test_or_a_dedicated_scenario(): void
    {
        $covered = [...array_column(self::redirects(), 0), 'mellat', 'saman', 'parsian', 'irankish', 'paystar', 'card', 'usdt_trc20', 'usdt_bep20', 'ton', 'usdt_ton', 'nowpayments', 'perfectmoney', 'payeer', 'webmoney', 'stars'];
        $this->assertSame([], array_diff(array_keys(app(GatewayRegistry::class)->all()), $covered));
        $this->assertCount(32, app(GatewayRegistry::class)->all());
    }

    public function test_plisio_currency_switch_and_partial_payment(): void
    {
        Http::fake(['*invoices/new*' => Http::response(['status' => 'success', 'data' => ['txn_id' => 'firstinvoice', 'invoice_url' => 'https://plisio.net/invoice/a']])]);
        [$payment] = $this->start('plisio', ['api_key' => 'k']);
        Http::swap(new Factory);
        Http::fake(['*operations/strangerinvoice*' => Http::response(['data' => ['status' => 'completed', 'source_amount' => '99', 'params' => ['order_number' => '12345']]]), '*operations/secondinvoice*' => Http::response(['data' => ['status' => 'completed', 'source_amount' => '1.00', 'params' => ['order_number' => (string) $payment->id]]]), '*operations/firstinvoice*' => Http::response(['data' => ['status' => 'cancelled duplicate']])]);
        $url = route('payment.notify', ['payment' => $payment->uuid]).'?json=true';
        $this->postJson($url, ['txn_id' => 'strangerinvoice', 'status' => 'completed'])->assertOk();
        $this->assertSame(0, $this->buyer->refresh()->balance);
        $this->postJson($url, ['txn_id' => 'secondinvoice', 'status' => 'completed'])->assertOk();
        $this->assertPaidOnce($payment);
    }

    private function soap(string $body): PromiseInterface
    {
        return Http::response('<?xml version="1.0"?><S:Envelope xmlns:S="http://schemas.xmlsoap.org/soap/envelope/"><S:Body>'.$body.'</S:Body></S:Envelope>');
    }

    public function test_mellat_verifies_then_settles(): void
    {
        Http::fake(['*?wsdl' => Http::response('<definitions targetNamespace="http://interfaces.core.sw.bps.com/"></definitions>'), '*' => function (Request $r) {
            return match (true) {
                str_contains($r->body(), 'bpPayRequest') => $this->soap('<ns2:bpPayRequestResponse xmlns:ns2="x"><return>0,RF77</return></ns2:bpPayRequestResponse>'),
                str_contains($r->body(), 'bpVerifyRequest') => $this->soap('<return>0</return>'), default => $this->soap('<return>0</return>'),
            };
        }]);
        [$payment, $start] = $this->start('mellat', ['terminal_id' => '1', 'username' => 'u', 'password' => 'p<&']);
        $this->assertSame(['form', 'RF77'], [$start->type, $start->data['RefId']]);
        Http::assertSent(fn (Request $r): bool => str_contains($r->body(), '<userPassword>p&lt;&amp;</userPassword>') && str_contains($r->body(), '<amount>1000000</amount>'));
        $payment->remember(['start' => ['type' => $start->type, 'url' => $start->url, 'data' => $start->data]]);
        $this->get(route('payment.go', ['payment' => $payment->uuid]))->assertOk()->assertSee('RF77')->assertSee('startpay.mellat');
        $order = $payment->refresh()->meta['bank_order'];
        $back = route('payment.callback', ['payment' => $payment->uuid]);
        // پاسخ مربوط به سفارش دیگری را نمی‌توان به این پرداخت چسباند
        $this->post($back, ['ResCode' => '0', 'RefId' => 'RF77', 'SaleOrderId' => '999', 'SaleReferenceId' => '5'])->assertOk();
        $this->assertSame(0, $this->buyer->refresh()->balance);
        $this->post($back, ['ResCode' => '0', 'RefId' => 'RF77', 'SaleOrderId' => $order, 'SaleReferenceId' => '5005', 'CardHolderPan' => '6104**1'])->assertOk()->assertSee('پرداخت موفق');
        Http::assertSent(fn (Request $r): bool => str_contains($r->body(), 'bpSettleRequest') && str_contains($r->body(), '<saleReferenceId>5005</saleReferenceId>'));
        $this->assertPaidOnce($payment);
    }

    public function test_mellat_cancelled_payment_fails(): void
    {
        Http::fake(['*' => $this->soap('<return>0,RF1</return>')]);
        [$payment] = $this->start('mellat', ['terminal_id' => '1', 'username' => 'u', 'password' => 'p']);
        $this->post(route('payment.callback', ['payment' => $payment->uuid]), ['ResCode' => '17', 'RefId' => 'RF1'])->assertOk()->assertSee('پرداخت انجام نشد');
        $this->assertSame(PaymentStatus::Failed, $payment->refresh()->status);
    }

    public function test_saman_receipt_cannot_be_used_twice(): void
    {
        Http::fake(['*onlinepg' => Http::sequence()->push(['status' => 1, 'token' => 'S1'])->push(['status' => 1, 'token' => 'S2']), '*VerifyTransaction' => Http::response(['ResultCode' => 0, 'TransactionDetail' => ['RRN' => '1', 'RefNum' => 'GOLD', 'AffectiveAmount' => 1000000]])]);
        $method = $this->method('saman', ['config' => ['terminal_id' => '1']]);
        [$first] = app(PaymentService::class)->start($this->buyer, $method, 100000);
        [$second] = app(PaymentService::class)->start($this->buyer, $method, 100000);
        $this->post(route('payment.callback', ['payment' => $first->uuid]), ['Status' => 2, 'ResNum' => $first->uuid, 'RefNum' => 'GOLD']);
        $this->assertSame(100000, $this->buyer->refresh()->balance);
        // همان رسید بانکی برای پرداخت دوم
        $this->post(route('payment.callback', ['payment' => $second->uuid]), ['Status' => 2, 'ResNum' => $second->uuid, 'RefNum' => 'GOLD'])->assertOk();
        $this->assertSame(100000, $this->buyer->refresh()->balance);
        $this->assertNotSame(PaymentStatus::Paid, $second->refresh()->status);
        $this->post(route('payment.callback', ['payment' => $second->uuid]), ['Status' => 2, 'ResNum' => $first->uuid, 'RefNum' => 'X'])->assertOk();
        $this->assertSame(100000, $this->buyer->refresh()->balance);
    }

    public function test_parsian(): void
    {
        Http::fake(['*SaleService.asmx' => $this->soap('<SalePaymentRequestResult><Token>777</Token><Message>ok</Message><Status>0</Status></SalePaymentRequestResult>'), '*ConfirmService.asmx' => $this->soap('<ConfirmPaymentResult><Status>0</Status><RRN>88</RRN><CardNumberMasked>6221</CardNumberMasked></ConfirmPaymentResult>'), '*' => Http::response('', 500)]);
        [$payment, $start] = $this->start('parsian', ['pin' => 'x']);
        $this->assertSame('https://pec.shaparak.ir/NewIPG/?Token=777', $start->url);
        $this->post(route('payment.callback', ['payment' => $payment->uuid]), ['Token' => 777, 'status' => 0])->assertSee('پرداخت موفق');
        $this->assertPaidOnce($payment);
    }

    public function test_irankish_envelope_is_encrypted_for_the_bank(): void
    {
        $pair = RSA::createKey(1024);
        $key = $pair->toString('PKCS8');
        $public = $pair->getPublicKey()->toString('PKCS8');
        Http::fake(['*tokenization/make' => Http::response(['responseCode' => '00', 'result' => ['token' => 'IK']]), '*confirmation/purchase' => Http::response(['responseCode' => '00', 'status' => true])]);
        [$payment, $start] = $this->start('irankish', ['terminal_id' => '08012345', 'acceptor_id' => 'a', 'password' => 'ABCDEF0123456789', 'public_key' => $public]);
        $this->assertSame('IK', $start->data['tokenIdentity']);
        Http::assertSent(function (Request $r) use ($key): bool {
            if (! str_contains($r->url(), 'tokenization')) {
                return false;
            }
            $sealed = (string) hex2bin((string) $r->data()['authenticationEnvelope']['data']);

            return openssl_private_decrypt($sealed, $plain, $key) && strlen($plain) === 48;
        });
        $this->post(route('payment.callback', ['payment' => $payment->uuid]), ['responseCode' => '00', 'token' => 'OTHER', 'retrievalReferenceNumber' => '1'])->assertOk();
        $this->assertSame(0, $this->buyer->refresh()->balance);
        $this->post(route('payment.callback', ['payment' => $payment->uuid]), ['responseCode' => '00', 'token' => 'IK', 'retrievalReferenceNumber' => '1', 'systemTraceAuditNumber' => '2'])->assertSee('پرداخت موفق');
        $this->assertPaidOnce($payment);
    }

    public function test_paystar_signs_both_requests(): void
    {
        Http::fake(['*pardakht/create' => Http::response(['status' => 1, 'data' => ['token' => 'T', 'ref_num' => 'RN']]), '*pardakht/verify' => Http::response(['status' => 1])]);
        [$payment, $start] = $this->start('paystar', ['gateway_id' => 'g', 'sign_key' => 'sk']);
        $this->assertSame('T', $start->data['token']);
        $sign = hash_hmac('sha512', "1000000#{$payment->uuid}#{$payment->callbackUrl()}", 'sk');
        Http::assertSent(fn (Request $r): bool => ($r->data()['sign'] ?? '') === $sign);
        $this->post(route('payment.callback', ['payment' => $payment->uuid]), ['status' => 1, 'ref_num' => 'RN', 'card_number' => '60', 'tracking_code' => '9'])->assertSee('پرداخت موفق');
        Http::assertSent(fn (Request $r): bool => ($r->data()['sign'] ?? '') === hash_hmac('sha512', '1000000#RN#60#9', 'sk'));
        $this->assertPaidOnce($payment);
    }

    public function test_signed_webhooks(): void
    {
        Http::fake(['*nowpayments.io*' => Http::response(['id' => '1', 'invoice_url' => 'https://nowpayments.io/payment/?iid=1'])]);
        [$payment] = $this->start('nowpayments', ['api_key' => 'k', 'ipn_secret' => 's']);
        $data = ['payment_status' => 'finished', 'order_id' => $payment->uuid, 'price_amount' => 1, 'payment_id' => 5077125051];
        ksort($data);
        $url = route('payment.notify', ['payment' => $payment->uuid]);
        $this->postJson($url, $data, ['x-nowpayments-sig' => 'fake'])->assertStatus(403);
        $this->assertSame(0, $this->buyer->refresh()->balance);
        $this->postJson($url, $data, ['x-nowpayments-sig' => hash_hmac('sha512', (string) json_encode($data), 's')])->assertOk();
        $this->assertPaidOnce($payment);
    }

    public function test_perfect_money_payeer_and_webmoney_signatures(): void
    {
        [$pm] = $this->start('perfectmoney', ['account' => 'U1234567', 'passphrase' => 'alt']);
        $body = ['PAYMENT_ID' => $pm->uuid, 'PAYEE_ACCOUNT' => 'U1234567', 'PAYMENT_AMOUNT' => '1.00', 'PAYMENT_UNITS' => 'USD', 'PAYMENT_BATCH_NUM' => '9', 'PAYER_ACCOUNT' => 'U7', 'TIMESTAMPGMT' => '1'];
        $hash = strtoupper(md5(implode(':', [$pm->uuid, 'U1234567', '1.00', 'USD', '9', 'U7', strtoupper(md5('alt')), '1'])));
        $this->post(route('payment.notify', ['payment' => $pm->uuid]), [...$body, 'V2_HASH' => 'X'])->assertStatus(403);
        $this->post(route('payment.notify', ['payment' => $pm->uuid]), [...$body, 'V2_HASH' => $hash])->assertOk();
        $this->assertSame(100000, $this->buyer->refresh()->balance);

        [$py, $form] = $this->start('payeer', ['shop' => '1', 'secret' => 'z']);
        $this->assertSame(strtoupper(hash('sha256', implode(':', ['1', $py->uuid, '1.00', 'USD', $form->data['m_desc'], 'z']))), $form->data['m_sign']);
        $fields = ['m_operation_id' => '44', 'm_operation_ps' => '1', 'm_operation_date' => 'd', 'm_operation_pay_date' => 'p', 'm_shop' => '1', 'm_orderid' => $py->uuid, 'm_amount' => '1.00', 'm_curr' => 'USD', 'm_desc' => 'x', 'm_status' => 'success'];
        $this->post(route('payment.notify', ['payment' => $py->uuid]), [...$fields, 'm_sign' => 'bad'])->assertStatus(403);
        $this->post(route('payment.notify', ['payment' => $py->uuid]), [...$fields, 'm_sign' => strtoupper(hash('sha256', implode(':', [...array_values($fields), 'z'])))])->assertOk()->assertSee($py->uuid.'|success');
        $this->assertSame(200000, $this->buyer->refresh()->balance);

        [$wm] = $this->start('webmoney', ['purse' => 'Z123456789012', 'secret' => 'q']);
        $f = ['LMI_PAYEE_PURSE' => 'Z123456789012', 'LMI_PAYMENT_AMOUNT' => '1.00', 'LMI_PAYMENT_NO' => (string) $wm->id, 'LMI_MODE' => '0', 'LMI_SYS_INVS_NO' => '1', 'LMI_SYS_TRANS_NO' => '2', 'LMI_SYS_TRANS_DATE' => 'd', 'LMI_PAYER_PURSE' => 'Z9', 'LMI_PAYER_WM' => '7'];
        $sign = strtoupper(hash('sha256', 'Z1234567890121.00'.$wm->id.'012dqZ97'));
        $this->post(route('payment.notify', ['payment' => $wm->uuid]), [...$f, 'LMI_PREREQUEST' => '1'])->assertOk()->assertSee('YES');
        $this->assertSame(200000, $this->buyer->refresh()->balance);
        $this->post(route('payment.notify', ['payment' => $wm->uuid]), [...$f, 'LMI_HASH' => $sign])->assertOk();
        $this->assertSame(300000, $this->buyer->refresh()->balance);
    }

    public function test_usdt_trc20_is_confirmed_automatically_and_fake_tokens_are_ignored(): void
    {
        CryptoWallet::query()->create(['network' => 'trc20', 'label' => 'x', 'address' => 'TWallet1']);
        $usdt = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
        $transfers = [];
        Http::fake(['api.trongrid.io/*' => function () use (&$transfers) {
            return Http::response(['data' => $transfers]);
        }]);
        [$payment, $start] = $this->start('usdt_trc20', []);
        $amount = (float) $start->data['amount'];
        $this->assertGreaterThan(1.0, $amount);
        $this->assertLessThan(1.02, $amount);
        $row = fn (string $contract, float $value, string $id, int $time) => ['transaction_id' => $id, 'token_info' => ['address' => $contract, 'decimals' => 6], 'block_timestamp' => $time * 1000, 'to' => 'TWallet1', 'type' => 'Transfer', 'value' => (string) (int) round($value * 1e6)];
        $transfers = [$row('TFakeToken', $amount, 'fake', time()), $row($usdt, $amount, 'old', time() - 9999), $row($usdt, $amount + 1, 'other', time())];
        app(PaymentService::class)->check($payment);
        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        $transfers[] = $row($usdt, $amount, str_repeat('ab', 32), time());
        $this->travel(3)->minutes();
        $this->assertSame(1, app(PaymentService::class)->sweep(), 'کران بدون دخالت کاربر واریز را پیدا می‌کند');
        $this->assertPaidOnce($payment);
        $this->assertSame(str_repeat('ab', 32), $payment->refresh()->txid);
    }

    public function test_two_open_crypto_invoices_never_share_an_amount(): void
    {
        CryptoWallet::query()->create(['network' => 'trc20', 'label' => 'x', 'address' => 'TWallet1']);
        $method = $this->method('usdt_trc20');
        $amounts = [];
        for ($i = 0; $i < 25; $i++) {
            [$payment] = app(PaymentService::class)->start($this->user($this->shop)->load('bot'), $method, 100000);
            $amounts[] = (string) $payment->crypto_amount;
        }
        $this->assertCount(25, array_unique($amounts));
    }

    public function test_txid_with_another_amount_goes_to_review(): void
    {
        CryptoWallet::query()->create(['network' => 'trc20', 'label' => 'x', 'address' => 'TWallet1']);
        $txid = str_repeat('cd', 32);
        [$payment] = $this->start('usdt_trc20', []);
        Http::fake(['api.trongrid.io/*' => Http::response(['data' => [['transaction_id' => $txid, 'token_info' => ['address' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t', 'decimals' => 6], 'block_timestamp' => time() * 1000, 'to' => 'TWallet1', 'type' => 'Transfer', 'value' => '500000']]])]);
        $payment->remember(['user_txid' => $txid]);
        app(PaymentService::class)->check($payment);
        $this->assertSame(PaymentStatus::Review, $payment->refresh()->status);
        $this->assertSame(0, $this->buyer->refresh()->balance);
    }

    public function test_bep20_reads_the_receipt_from_the_chain(): void
    {
        $wallet = '0x1111111111111111111111111111111111111111';
        CryptoWallet::query()->create(['network' => 'bep20', 'label' => 'x', 'address' => $wallet]);
        [$payment, $start] = $this->start('usdt_bep20', ['confirmations' => 12]);
        $this->assertTrue($start->data['ask_txid']);
        $units = bcmul((string) $start->data['amount'], bcpow('10', '18'));
        $hex = '';
        for ($n = bcadd($units, '0', 0); bccomp($n, '0') > 0; $n = bcdiv($n, '16', 0)) {
            $hex = dechex((int) bcmod($n, '16')).$hex;
        }
        $latest = '0x'.dechex(1005);
        Http::fake(['bsc-dataseed.binance.org*' => function (Request $r) use ($wallet, $hex, &$latest) {
            return Http::response(['jsonrpc' => '2.0', 'result' => match ($r->data()['method']) {
                'eth_blockNumber' => $latest, 'eth_getBlockByNumber' => ['timestamp' => '0x'.dechex(time())],
                default => ['status' => '0x1', 'blockNumber' => '0x'.dechex(1000), 'logs' => [['address' => '0x55d398326f99059ff775485246999027b3197955', 'topics' => ['0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef', '0x'.str_repeat('0', 64), '0x'.str_repeat('0', 24).substr($wallet, 2)], 'data' => '0x'.str_pad($hex, 64, '0', STR_PAD_LEFT)]]],
            }]);
        }]);
        $payment->remember(['user_txid' => '0x'.str_repeat('ef', 32)]);
        app(PaymentService::class)->check($payment);
        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status, 'تعداد تأیید شبکه هنوز کافی نیست');
        $latest = '0x'.dechex(1020);
        app(PaymentService::class)->check($payment);
        $this->assertPaidOnce($payment);
    }

    public function test_ton_uses_the_memo_and_usdt_on_ton_the_amount(): void
    {
        ExchangeRate::query()->create(['symbol' => 'TON', 'toman' => 200000, 'source' => 'x', 'fetched_at' => now()]);
        $this->settings(['rates.mode' => 'auto']);
        CryptoWallet::query()->create(['network' => 'ton', 'label' => 'x', 'address' => 'UQabc']);
        [$payment, $start] = $this->start('ton', []);
        $memo = (string) $start->data['memo'];
        $this->assertNotSame('', $memo);
        $nano = (int) round((float) $start->data['amount'] * 1e9);
        Http::fake(['toncenter.com/api/v2/*' => Http::sequence()
            ->push(['ok' => true, 'result' => [['utime' => time(), 'transaction_id' => ['hash' => 'h1'], 'in_msg' => ['value' => (string) $nano, 'message' => 'wrong']]]])
            ->push(['ok' => true, 'result' => [['utime' => time(), 'transaction_id' => ['hash' => base64_encode(str_repeat('z', 32))], 'in_msg' => ['value' => (string) $nano, 'message' => strtolower($memo)]]]])]);
        app(PaymentService::class)->check($payment);
        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        app(PaymentService::class)->check($payment);
        $this->assertPaidOnce($payment);
    }

    public function test_usdt_on_ton_matches_the_unique_amount_and_skips_failed_transfers(): void
    {
        $this->settings(['rates.mode' => 'manual', 'rates.usdt' => 100000]);
        CryptoWallet::query()->create(['network' => 'usdt_ton', 'label' => 'x', 'address' => 'UQabc']);
        [$payment, $start] = $this->start('usdt_ton', []);
        $units = (string) (int) round((float) $start->data['amount'] * 1e6);
        $row = ['transaction_hash' => base64_encode(str_repeat('k', 32)), 'amount' => $units, 'transaction_now' => time(), 'transaction_aborted' => false];
        Http::fake(['toncenter.com/api/v3/jetton/transfers*' => Http::sequence()
            ->push(['jetton_transfers' => [[...$row, 'transaction_aborted' => true], [...$row, 'amount' => (string) ((int) $units - 100)], [...$row, 'transaction_now' => time() - 86400]]])
            ->push(['jetton_transfers' => [$row]])]);
        app(PaymentService::class)->check($payment);
        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status, 'تراکنش ناموفق، مبلغ اشتباه و تراکنش قدیمی پذیرفته نمی‌شود');
        app(PaymentService::class)->check($payment);
        $this->assertPaidOnce($payment);
    }

    public function test_card_to_card_amount_is_unique_and_bank_sms_confirms_it(): void
    {
        BankCard::query()->create(['number' => '6037991234567893', 'holder' => 'علی', 'bank' => 'ملی']);
        $method = $this->method('card', ['config' => ['unique' => true]]);
        $order = app(OrderService::class)->buy($this->buyer, $this->product(), []);
        [$payment] = app(PaymentService::class)->start($this->buyer, $method, 100000, $order);
        $rial = $payment->refresh()->payable_rial;
        $this->assertGreaterThan(1000000, $rial);
        $sms = app(BankSmsService::class);
        $this->assertNull($sms->receive('بانک ملی: برداشت '.number_format($rial).' از کارت 7893', 'BMI', '1'));
        $this->assertNull($sms->receive('رمز پویا: 123456 مبلغ '.number_format($rial), 'BMI', '2'));
        $this->settings(['sms.secret' => 'key']);
        $text = "بانک ملی ایران\nواریز: ".number_format($rial)."\nکارت: *7893\nمانده: 55,000,000";
        $this->postJson('/hooks/sms', ['message' => $text], ['X-Sms-Token' => 'bad'])->assertStatus(403);
        $this->postJson('/hooks/sms', ['message' => $text], ['X-Sms-Token' => 'key'])->assertOk()->assertJson(['matched' => true]);
        $this->assertSame(PaymentStatus::Paid, $payment->refresh()->status);
        $this->assertSame(OrderStatus::Completed, $order->refresh()->status);
        // تکرار همان پیامک اثری ندارد
        $this->postJson('/hooks/sms', ['message' => $text], ['X-Sms-Token' => 'key'])->assertOk()->assertJson(['matched' => false]);
        $this->assertSame(1, WalletTransaction::query()->where('type', TxType::Deposit)->count());
    }

    public function test_bank_sms_formats(): void
    {
        $sms = app(BankSmsService::class);
        foreach ([
            ["*بانک ملت*\nواریز:1,000,370\nمانده:2,000,000", 1000370], ["بانك سامان\nواريز مبلغ ۱٬۰۰۰٬۳۷۰ ریال به کارت 6219*7893", 1000370], ["1,000,370+\nانتقال از پايا\nمانده 9,999,999", 1000370], ["+1,000,370\nبلوبانک", 1000370], ['بلو: مبلغ 100,037 تومان به حساب شما واریز شد', 1000370],
            ["برداشت:1,000,370\nمانده:1", null], ['خرید 1,000,370 ریال', null], ['رمز دوم شما 987654', null], ['تخفیف ویژه! 50% آف', null],
        ] as [$text, $expected]) {
            $this->assertSame($expected, $sms->parse($text)['rial'] ?? null, $text);
        }
        $this->assertSame('7893', $sms->parse("واریز 1,000,370\nکارت: 6037-99**-****-7893")['card'] ?? null);
    }

    public function test_cards_rotate_and_respect_the_daily_limit(): void
    {
        $a = BankCard::query()->create(['number' => '6037991111111111', 'holder' => 'الف', 'bank' => 'ملی', 'daily_limit' => 150000]);
        $b = BankCard::query()->create(['number' => '6037992222222222', 'holder' => 'ب', 'bank' => 'ملت']);
        $method = $this->method('card');
        $used = [];
        for ($i = 0; $i < 4; $i++) {
            $this->travel(1)->seconds();
            [$payment] = app(PaymentService::class)->start($this->user($this->shop)->load('bot'), $method, 100000);
            $payment->update(['status' => PaymentStatus::Paid]);
            $used[] = $payment->bank_card_id;
        }
        $this->assertSame([$a->id, $b->id, $b->id, $b->id], $used);
    }

    public function test_gateway_outage_gives_a_readable_message(): void
    {
        Http::fake(['*' => fn () => throw new ConnectionException('cURL error 28')]);
        try {
            $this->start('zarinpal', ['merchant_id' => 'm']);
            $this->fail();
        } catch (ShopException $e) {
            $this->assertStringContainsString('ارتباط با درگاه برقرار نشد', $e->getMessage());
        }
        $this->assertSame(PaymentStatus::Failed, Payment::query()->sole()->status);
        $this->assertSame(1, PaymentMethod::query()->count());
    }
}
