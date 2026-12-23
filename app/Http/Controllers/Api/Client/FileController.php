<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Client;

use App\Models\Order;
use App\Models\TicketMessage;
use App\Services\Media\PrivateFile;
use App\Services\Orders\InvoicePdf;
use App\Services\Support\TicketService;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

/**
 * فایل‌هایی که باید در مرورگر یا دانلودر گوشی باز شوند؛ آنجا نمی‌شود سربرگ Authorization فرستاد.
 * API برای صاحب فایل یک لینک امضاشده می‌سازد که پس از یک ساعت از کار می‌افتد.
 */
final class FileController
{
    public const MINUTES = 60;

    public static function link(string $kind, int $id): string
    {
        return URL::temporarySignedRoute('signed.file', now()->addMinutes(self::MINUTES), ['kind' => $kind, 'id' => $id]);
    }

    public function __invoke(InvoicePdf $invoice, TicketService $tickets, string $kind, int $id): Response
    {
        if ($kind === 'invoice') {
            $order = Order::query()->with('bot')->findOrFail($id);
            abort_unless($invoice->available($order), 404);

            return response($invoice->render($order), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$invoice->name($order).'"', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        }

        return PrivateFile::response($tickets->attachment(TicketMessage::query()->with('ticket.user.bot')->findOrFail($id)));
    }
}
