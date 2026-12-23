<?php

declare(strict_types=1);

namespace App\Services\Orders;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Exceptions\ShopException;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Mpdf\Config\ConfigVariables;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/** فاکتور PDF فارسی و راست‌به‌چپ با نام، لوگو و رنگ همان ربات. */
final class InvoicePdf
{
    /** فاکتور فقط برای سفارشی صادر می‌شود که پولش گرفته شده است. */
    public function available(Order $order): bool
    {
        return (bool) setting('invoice.enabled', true, $order->bot_id) && $order->paid_at !== null && ! in_array($order->status, [OrderStatus::Pending, OrderStatus::Cancelled, OrderStatus::Expired], true);
    }

    public function name(Order $order): string
    {
        return 'invoice-'.$order->code.'.pdf';
    }

    public function render(Order $order): string
    {
        if (! $this->available($order)) {
            throw new ShopException('برای این سفارش فاکتور صادر نمی‌شود؛ فاکتور بعد از پرداخت آماده می‌شود.');
        }
        $order->loadMissing('bot', 'user', 'product', 'service', 'payments.method');
        $temp = storage_path('app/tmp/mpdf');
        File::ensureDirectoryExists($temp, 0750);
        $pdf = new Mpdf([
            'mode' => 'utf-8', 'format' => 'A4', 'margin_top' => 0, 'margin_bottom' => 14, 'margin_left' => 0, 'margin_right' => 0, 'tempDir' => $temp,
            // فقط وزیرمتن؛ فونت‌های همراه mPDF (حدود ۹۰ مگابایت) لازم نیستند و در بسته نصب نمی‌آیند
            'fontDir' => [resource_path('fonts'), ...(new ConfigVariables)->getDefaults()['fontDir']],
            'fontdata' => ['vazirmatn' => ['R' => 'Vazirmatn-Medium.ttf', 'B' => 'Vazirmatn-Bold.ttf', 'useOTL' => 0xFF, 'useKashida' => 0]],
            'default_font' => 'vazirmatn', 'default_font_size' => 10, 'backupSubsFont' => ['vazirmatn'], 'backupSIPFont' => 'vazirmatn', 'autoScriptToLang' => false, 'autoLangToFont' => false,
        ]);
        $pdf->SetDirectionality('rtl');
        $pdf->SetTitle('فاکتور '.$order->code);
        $pdf->SetCreator((string) setting('general.brand', $order->bot->name, $order->bot->id));
        $pdf->WriteHTML(view('pdf.invoice', $this->data($order))->render());

        return $pdf->Output('', Destination::STRING_RETURN);
    }

    /** @return array<string,mixed> */
    private function data(Order $order): array
    {
        $bot = $order->bot;
        $payments = $order->payments->filter(fn (Payment $p): bool => $p->status === PaymentStatus::Paid)->values();
        $online = (int) $payments->sum('amount');

        return [
            'brand' => (string) setting('general.brand', $bot->name, $bot->id), 'color' => preg_match('/^#[0-9a-f]{6}$/i', (string) $bot->color) === 1 ? $bot->color : '#6366f1', 'logo' => $this->logo((string) $bot->logo ?: (string) setting('appearance.logo', '', $bot->id)),
            'seller' => trim((string) setting('invoice.seller', '', $bot->id)), 'note' => trim((string) setting('invoice.note', '', $bot->id)), 'support' => trim((string) setting('general.support', '', $bot->id)), 'bot' => (string) $bot->username,
            'code' => $order->code, 'date' => Jalali::format($order->paid_at, 'j F Y ساعت H:i'), 'status' => $order->status === OrderStatus::Refunded ? 'مبلغ این سفارش برگشت داده شده است' : 'پرداخت شد', 'refunded' => $order->status === OrderStatus::Refunded,
            'customer' => $order->user->displayName(), 'phone' => $order->user->phone !== null ? Fa::digits(ltrim($order->user->phone, '+')) : '', 'customer_id' => $order->user->telegram_id !== null ? Fa::digits((string) $order->user->telegram_id) : (string) $order->user->external_id,
            'title' => $order->title().($order->quantity > 1 ? ' × '.Fa::digits($order->quantity) : ''), 'service' => (string) ($order->service->name ?? ''),
            'lines' => collect($order->lines ?? [])->map(fn (array $l): array => ['label' => (string) $l['label'], 'amount' => (int) $l['amount']])->values()->all(),
            'subtotal' => $order->subtotal, 'total' => $order->total,
            'payments' => $payments->map(fn (Payment $p): array => ['title' => (string) ($p->method->title ?? $p->gateway), 'reference' => (string) $p->reference, 'date' => Jalali::format($p->paid_at ?? $p->created_at), 'amount' => $p->amount])->all(),
            'wallet' => max(0, $order->total - $online),
        ];
    }

    /** لوگو فقط از پوشه آپلود خود پنل خوانده می‌شود، نه از آدرس اینترنتی. */
    private function logo(string $path): ?string
    {
        if (! str_starts_with($path, 'uploads/') || str_contains($path, '..') || ! in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['png', 'jpg', 'jpeg'], true) || ! Storage::disk('public')->exists($path)) {
            return null;
        }

        return Storage::disk('public')->path($path);
    }
}
