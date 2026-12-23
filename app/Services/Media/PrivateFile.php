<?php

declare(strict_types=1);

namespace App\Services\Media;

use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/** فایل‌های خصوصی (رسید و پیوست تیکت) بیرون از پوشه عمومی‌اند و فقط پس از بررسی دسترسی از اینجا فرستاده می‌شوند. */
final class PrivateFile
{
    private const TYPES = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif', 'mp4' => 'video/mp4', 'pdf' => 'application/pdf', 'zip' => 'application/zip'];

    /** فقط نوع‌های بی‌خطر داخل مرورگر باز می‌شوند؛ بقیه دانلود می‌شوند تا کد داخل فایل اجرا نشود. */
    public static function response(?string $path): Response
    {
        $disk = Storage::disk('local');
        if ($path === null || $path === '' || str_contains($path, '..') || ! $disk->exists($path)) {
            abort(404);
        }
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $inline = in_array($extension, ['jpg', 'png', 'webp', 'gif', 'mp4', 'pdf'], true);

        return response()->file($disk->path($path), ['Content-Type' => self::TYPES[$extension] ?? 'application/octet-stream', 'Content-Disposition' => ($inline ? 'inline' : 'attachment').'; filename="'.basename($path).'"', 'Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }
}
