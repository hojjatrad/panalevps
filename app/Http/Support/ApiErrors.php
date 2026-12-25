<?php

declare(strict_types=1);

namespace App\Http\Support;

use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/** شکل یکسان خطاهای API: همیشه «message» فارسی و «error» ثابت؛ نام کلاس و جدول هیچ‌وقت بیرون نمی‌رود. */
final class ApiErrors
{
    private const KNOWN = [
        400 => ['bad_request', 'درخواست نامعتبر است.'], 401 => ['unauthenticated', 'ابتدا وارد شوید.'], 403 => ['forbidden', 'اجازه این کار را ندارید.'], 404 => ['not_found', 'پیدا نشد.'], 405 => ['method_not_allowed', 'این روش برای این آدرس پشتیبانی نمی‌شود.'],
        413 => ['too_large', 'حجم فایل بیش از حد مجاز است.'], 422 => ['invalid', 'اطلاعات فرستاده‌شده درست نیست.'], 429 => ['too_many_requests', 'درخواست‌ها زیاد است. کمی بعد دوباره امتحان کنید.'], 503 => ['maintenance', 'در حال به‌روزرسانی هستیم. چند دقیقه دیگر سر بزنید.'],
    ];

    public static function tidy(Response $response, int $status): Response
    {
        if (! $response instanceof JsonResponse) {
            return $response;
        }
        $data = (array) $response->getData(true);
        if (isset($data['error']) && is_string($data['error'])) {
            return $response;
        }
        [$code, $message] = self::KNOWN[$status] ?? ['server_error', 'خطایی در سرور رخ داد. دوباره امتحان کنید.'];
        // متن اعتبارسنجی فارسی است و می‌ماند؛ بقیه متن‌های پیش‌فرض لاراول انگلیسی‌اند
        $keep = $status === 422 && isset($data['errors']) ? ['message' => $data['message'], 'errors' => $data['errors']] : ['message' => $message];
        $debug = config('app.debug') && isset($data['exception']) ? ['debug' => array_intersect_key($data, ['message' => 1, 'exception' => 1, 'file' => 1, 'line' => 1])] : [];

        return $response->setData([...$keep, 'error' => $code, ...$debug]);
    }
}
