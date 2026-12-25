<?php

declare(strict_types=1);

namespace App\Services\Support;

use App\Core\Hooks\Hooks;
use App\Exceptions\ShopException;
use App\Models\Admin;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\TicketMessage;
use App\Models\User;
use App\Telegram\Api\TelegramClient;
use App\Telegram\Api\TelegramException;
use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** چرخه تیکت. پیام‌ها هم از ربات و هم از پنل مدیریت از همین سرویس می‌گذرند. */
final class TicketService
{
    private const TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf', 'application/zip' => 'zip', 'text/plain' => 'txt'];

    /** سقف دانلود فایل در Bot API عمومی */
    private const MAX_DOWNLOAD = 20_971_520;

    public function __construct(private readonly Hooks $hooks) {}

    /** مسیر فایل پیوست روی دیسک. پیوستی که از ربات آمده روی تلگرام است؛ یک بار دانلود و نگهداری می‌شود. */
    public function attachment(TicketMessage $message): ?string
    {
        if ($message->file_path === null && $message->file_id !== null) {
            $bot = $message->ticket?->user?->bot;
            if ($bot === null) {
                return null;
            }
            try {
                $content = TelegramClient::for($bot)->download($message->file_id, self::MAX_DOWNLOAD);
            } catch (TelegramException|ShopException) {
                return null; // فایل قدیمی یا بزرگ‌تر از سقف تلگرام
            }
            $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($content) ?: '';
            $path = 'tickets/'.$message->ticket_id.'/'.Str::random(32).'.'.(self::TYPES[$mime] ?? ($mime === 'video/mp4' ? 'mp4' : 'bin'));
            Storage::disk('local')->put($path, $content);
            $message->update(['file_path' => $path]);
        }

        return $message->file_path;
    }

    /** @param array{type:string,id?:string,path?:string}|null $media */
    public function open(User $user, ?int $departmentId, string $text, ?array $media = null, string $priority = 'normal', ?int $serviceId = null): Ticket
    {
        $this->assertBody($text, $media);
        if (Ticket::query()->where('user_id', $user->id)->where('status', '!=', 'closed')->count() >= 5) {
            throw new ShopException('شما ۵ تیکت باز دارید. لطفاً گفتگو را در یکی از همان‌ها ادامه دهید.');
        }
        $department = $departmentId !== null ? TicketDepartment::query()->active()->forBot($user->bot_id)->find($departmentId) : null;
        $ticket = DB::transaction(function () use ($user, $department, $text, $media, $priority, $serviceId): Ticket {
            $ticket = Ticket::query()->create(['bot_id' => $user->bot_id, 'user_id' => $user->id, 'department_id' => $department?->id, 'service_id' => $serviceId, 'subject' => Str::limit(trim(strtok($text, "\n") ?: 'بدون متن'), 60), 'priority' => $priority, 'status' => 'open', 'last_reply_at' => now()]);
            $this->message($ticket, 'user', $user->displayName(), $text, $media);

            return $ticket;
        });
        $ticket->setRelation('user', $user)->setRelation('department', $department);
        $this->hooks->fire('ticket.opened', $ticket, $text, $media);

        return $ticket;
    }

    /** @param array{type:string,id?:string,path?:string}|null $media */
    public function userReply(Ticket $ticket, User $user, string $text, ?array $media = null): TicketMessage
    {
        $this->assertBody($text, $media);
        if ($ticket->status === 'closed') {
            throw new ShopException('این تیکت بسته شده است. برای پیگیری یک تیکت تازه بسازید.');
        }
        $message = $this->message($ticket, 'user', $user->displayName(), $text, $media);
        $ticket->update(['status' => 'waiting', 'last_reply_at' => now()]);
        $this->hooks->fire('ticket.user_replied', $ticket->setRelation('user', $user), $text, $media);

        return $message;
    }

    /** @param array{type:string,id?:string,path?:string}|null $media */
    public function adminReply(Ticket $ticket, ?Admin $admin, string $text, ?array $media = null, bool $internal = false): TicketMessage
    {
        $this->assertBody($text, $media);
        $message = $this->message($ticket, 'admin', $admin->name ?? 'پشتیبانی', $text, $media, $internal, $admin?->id);
        if (! $internal) {
            $ticket->update(['status' => 'answered', 'last_reply_at' => now(), 'closed_at' => null, 'assigned_to' => $ticket->assigned_to ?? $admin?->id]);
            $this->hooks->fire('ticket.answered', $ticket, $message);
        }

        return $message;
    }

    /**
     * فایلی که از پنل، مینی‌اپ یا نرم‌افزار آپلود شده؛ نوع آن از محتوای فایل تشخیص داده می‌شود نه از نامش.
     *
     * @return array{type:string, path:string}
     */
    public function store(UploadedFile $file): array
    {
        $extension = self::TYPES[(string) $file->getMimeType()] ?? throw new ShopException('فقط عکس، PDF، ZIP و فایل متنی پذیرفته می‌شود.');
        $path = 'tickets/'.now()->format('Y-m').'/'.Str::lower(Str::random(40)).'.'.$extension;
        Storage::disk('local')->put($path, (string) $file->getContent());

        return ['type' => in_array($extension, ['jpg', 'png', 'webp'], true) ? 'photo' : 'document', 'path' => $path];
    }

    public function rate(Ticket $ticket, int $stars): void
    {
        if ($ticket->status !== 'closed') {
            throw new ShopException('امتیاز پس از بسته شدن تیکت ثبت می‌شود.');
        }
        $ticket->update(['rating' => max(1, min(5, $stars))]);
    }

    public function close(Ticket $ticket, string $by): void
    {
        if ($ticket->status === 'closed') {
            return;
        }
        $ticket->update(['status' => 'closed', 'closed_at' => now()]);
        $this->hooks->fire('ticket.closed', $ticket, $by);
    }

    /** @param array{type:string,id?:string,path?:string}|null $media */
    private function message(Ticket $ticket, string $sender, string $name, string $text, ?array $media, bool $internal = false, ?int $adminId = null): TicketMessage
    {
        return $ticket->messages()->create(['sender' => $sender, 'admin_id' => $adminId, 'sender_name' => Str::limit($name, 95, ''), 'body' => $text !== '' ? $text : null, 'file_type' => $media['type'] ?? null, 'file_id' => $media['id'] ?? null, 'file_path' => $media['path'] ?? null, 'is_internal' => $internal, 'created_at' => now()]);
    }

    /** @param array{type:string,id?:string,path?:string}|null $media */
    private function assertBody(string $text, ?array $media): void
    {
        if (trim($text) === '' && $media === null) {
            throw new ShopException('متن پیام خالی است.');
        }
        if (mb_strlen($text) > 3500) {
            throw new ShopException('متن پیام خیلی بلند است؛ آن را کوتاه‌تر کنید.');
        }
    }
}
