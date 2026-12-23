<?php

declare(strict_types=1);

namespace App\Http\Controllers\Pay;

use App\Services\Payments\BankSmsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** وب‌هوک برنامه انتقال پیامک اندروید (SMS Forwarder و مانند آن). */
final class BankSmsController
{
    public function __invoke(Request $request, BankSmsService $sms): JsonResponse
    {
        $secret = (string) setting('sms.secret', '');
        $given = (string) ($request->header('X-Sms-Token') ?? $request->query('token'));
        if ($secret === '' || ! hash_equals($secret, $given)) {
            return response()->json(['ok' => false], 403);
        }
        // برنامه‌های مختلف نام فیلد متفاوتی می‌فرستند
        $body = (string) ($request->input('message') ?? $request->input('text') ?? $request->input('body') ?? $request->input('msg') ?? $request->getContent());
        if (trim($body) === '' || mb_strlen($body) > 2000) {
            return response()->json(['ok' => false], 422);
        }
        $payment = $sms->receive($body, (string) ($request->input('from') ?? $request->input('sender') ?? ''), (string) ($request->input('time') ?? $request->input('sentStamp') ?? ''));

        return response()->json(['ok' => true, 'matched' => $payment !== null]);
    }
}
