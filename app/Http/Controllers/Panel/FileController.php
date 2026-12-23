<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Exceptions\ShopException;
use App\Models\Payment;
use App\Models\TicketMessage;
use App\Telegram\Api\TelegramClient;
use App\Telegram\Api\TelegramException;
use finfo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class FileController extends Controller
{
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'video/mp4' => 'mp4', 'application/pdf' => 'pdf', 'application/zip' => 'zip', 'application/vnd.android.package-archive' => 'apk'];

    /** نوع فایل از روی محتوایش تشخیص داده می‌شود، نه نامی که کاربر داده؛ SVG و HTML پذیرفته نمی‌شوند. */
    public function upload(Request $request): JsonResponse
    {
        $admin = $this->admin();
        if (! $admin->allowed('content.edit') && ! $admin->allowed('catalog.edit') && ! $admin->allowed('settings.edit') && ! $admin->allowed('marketing.edit') && ! $admin->allowed('bots.edit')) {
            abort(403);
        }
        $request->validate(['file' => ['required', 'file', 'max:51200']], [], ['file' => 'فایل']);
        /** @var UploadedFile $file */
        $file = $request->file('file');
        $extension = self::TYPES[(string) $file->getMimeType()] ?? throw new ShopException('این نوع فایل پذیرفته نمی‌شود. عکس، ویدیوی MP4، PDF یا ZIP بفرستید.');
        $path = 'uploads/'.now()->format('Y-m').'/'.Str::lower(Str::random(32)).'.'.$extension;
        Storage::disk('public')->put($path, (string) $file->getContent());

        return response()->json(['path' => $path, 'url' => route('media', ['path' => substr($path, 8)])]);
    }

    /** رسید پرداخت بیرون از پوشه عمومی است و فقط مدیر مجاز آن را می‌بیند. */
    public function receipt(int $id): Response
    {
        $admin = $this->need('payments.view');
        $payment = Payment::query()->when(! empty($admin->bot_ids), fn ($q) => $q->whereIn('bot_id', (array) $admin->bot_ids))->findOrFail($id);

        return $this->serve((string) $payment->receipt);
    }

    /** پیوست تیکت روی تلگرام است؛ یک بار دانلود و نگهداری می‌شود. */
    public function ticket(int $id): Response
    {
        $admin = $this->need('tickets.view');
        $message = TicketMessage::query()->with('ticket.user.bot')->findOrFail($id);
        $bot = $message->ticket?->user?->bot;
        if ($bot === null || ! $admin->canAccessBot($message->ticket?->bot_id)) {
            abort(404);
        }
        if ($message->file_path === null && $message->file_id !== null) {
            try {
                $content = TelegramClient::for($bot)->download($message->file_id, 20_971_520);
            } catch (TelegramException) {
                abort(404);
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($content) ?: '';
            $path = 'tickets/'.$message->ticket_id.'/'.Str::random(32).'.'.(self::TYPES[$mime] ?? 'bin');
            Storage::disk('local')->put($path, $content);
            $message->update(['file_path' => $path]);
        }

        return $this->serve((string) $message->file_path);
    }

    private function serve(string $path): Response
    {
        $disk = Storage::disk('local');
        if ($path === '' || str_contains($path, '..') || ! $disk->exists($path)) {
            abort(404);
        }
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $inline = in_array($extension, ['jpg', 'png', 'webp', 'gif', 'pdf'], true);

        return response()->file($disk->path($path), ['Content-Type' => array_flip(self::TYPES)[$extension] ?? 'application/octet-stream', 'Content-Disposition' => ($inline ? 'inline' : 'attachment').'; filename="'.basename($path).'"', 'Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** فایل‌های عمومی (لوگو و عکس منو). به symlink نیاز ندارد، چون روی بعضی هاست‌ها ساخته نمی‌شود. */
    public function media(string $path): Response
    {
        $disk = Storage::disk('public');
        $path = 'uploads/'.$path;
        if (str_contains($path, '..') || ! $disk->exists($path)) {
            abort(404);
        }

        return response()->file($disk->path($path), ['Cache-Control' => 'public, max-age=31536000, immutable', 'X-Content-Type-Options' => 'nosniff']);
    }
}
