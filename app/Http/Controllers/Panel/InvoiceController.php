<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Models\Order;
use App\Panel\ResourceManager;
use App\Services\Orders\InvoicePdf;
use Illuminate\Http\Response;

/** دانلود فاکتور PDF یک سفارش؛ مدیر محدود فقط سفارش‌های ربات خودش را می‌بیند. */
final class InvoiceController extends Controller
{
    public function __invoke(ResourceManager $manager, InvoicePdf $invoice, int $id): Response
    {
        $order = $manager->find($manager->open('orders', $this->admin()), $id);
        abort_unless($order instanceof Order && $invoice->available($order), 404);

        return response($invoice->render($order), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'attachment; filename="'.$invoice->name($order).'"']);
    }
}
