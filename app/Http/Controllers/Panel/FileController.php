<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Exceptions\ShopException;
use App\Models\Payment;
use App\Models\TicketMessage;
use App\Services\Media\PrivateFile;
use App\Services\Support\TicketService;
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

        return PrivateFile::response($payment->receipt);
    }

    public function ticket(TicketService $tickets, int $id): Response
    {
        $admin = $this->need('tickets.view');
        $message = TicketMessage::query()->with('ticket.user.bot')->findOrFail($id);
        abort_unless($admin->canAccessBot($message->ticket?->bot_id), 404);

        return PrivateFile::response($tickets->attachment($message));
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
