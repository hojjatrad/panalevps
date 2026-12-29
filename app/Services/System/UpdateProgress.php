<?php

declare(strict_types=1);

namespace App\Services\System;

/**
 * وضعیت زنده نصب به‌روزرسانی. در فایل نگه داشته می‌شود، چون در حالت تعمیر و بعد از جایگزینی کد
 * هم باید خوانده شود (کش و دیتابیس در این فاصله ممکن است در دسترس نباشند).
 */
final class UpdateProgress
{
    /** مرحله‌ها به ترتیب؛ هر مرحله برچسب و درصدی دارد که از آن‌جا شروع می‌شود. */
    public const STEPS = [
        ['آماده‌سازی', 0],
        ['دانلود بسته از GitHub', 5],
        ['بررسی امضا و checksum', 20],
        ['بازکردن بسته', 23],
        ['بررسی سازگاری با سرور', 26],
        ['بکاپ دیتابیس و فایل‌ها', 28],
        ['جایگزینی فایل‌های برنامه', 50],
        ['به‌روزرسانی ساختار دیتابیس', 70],
        ['پایان کار و بررسی نهایی', 96],
    ];

    /**
     * اگر پردازه‌ی نصب دیگر زنده نباشد، نصب قطع شده است. اگر PID ثبت نشده باشد (نسخه قدیمی)،
     * بعد از این مدت بی‌صدا بودن قطع فرض می‌شود (ثانیه).
     */
    private const STALE_AFTER = 900;

    /** وضعیت «در صف» بیشتر از این مدت بماند یعنی پردازه‌ی نصب شروع نشده است (ثانیه). */
    private const QUEUE_TIMEOUT = 120;

    private int $lastWrite = 0;

    public static function path(): string
    {
        return storage_path('app/update-progress.json');
    }

    /** پردازه‌ی نصب همین‌جا شروع شده؛ PID خودش را ثبت می‌کند تا زنده بودنش قابل بررسی باشد. */
    public function start(): void
    {
        $this->write(['status' => 'running', 'step' => 0, 'percent' => 0, 'detail' => '', 'started_at' => time(), 'error' => null, 'pid' => getmypid() ?: 0]);
    }

    /** درخواست نصب ثبت شده و پردازه‌ی جدا هنوز شروع نکرده است. */
    public function queue(): void
    {
        $this->write(['status' => 'queued', 'step' => 0, 'percent' => 0, 'detail' => 'در صف شروع نصب', 'started_at' => time(), 'error' => null, 'pid' => 0]);
    }

    /** آیا یک نصب در حال انجام است (و قطع نشده)؟ */
    public function active(): bool
    {
        return $this->read()['status'] === 'running';
    }

    /** پاک کردن وضعیت گیرکرده؛ فقط وقتی که نصبی زنده نیست. */
    public function reset(): void
    {
        $this->write(['status' => 'idle', 'step' => 0, 'percent' => 0, 'detail' => '', 'error' => null, 'pid' => 0]);
    }

    public static function alive(int $pid): bool
    {
        if ($pid <= 0) {
            return false;
        }

        return function_exists('posix_kill') ? @posix_kill($pid, 0) : is_dir('/proc/'.$pid);
    }

    public function step(int $index, string $detail = ''): void
    {
        $this->write(['status' => 'running', 'step' => $index, 'percent' => self::STEPS[$index][1], 'detail' => $detail]);
    }

    /** پیشرفت دانلود بسته؛ بین مرحله ۱ و ۲ (۵ تا ۲۰ درصد) نشان داده می‌شود. ذخیره هر ثانیه یک بار. */
    public function download(int $done, int $total): void
    {
        if ($total <= 0 || ($done < $total && time() - $this->lastWrite < 1)) {
            return;
        }
        $this->lastWrite = time();
        $share = min(1, $done / $total);
        $this->write(['status' => 'running', 'step' => 1, 'percent' => (int) round(5 + 15 * $share), 'detail' => (int) round($share * 100).'٪ دانلود شد']);
    }

    public function detail(string $detail): void
    {
        $this->write(['detail' => $detail]);
    }

    public function finish(): void
    {
        $this->write(['status' => 'done', 'step' => count(self::STEPS) - 1, 'percent' => 100, 'detail' => '', 'error' => null]);
    }

    public function fail(string $message): void
    {
        $this->write(['status' => 'failed', 'detail' => '', 'error' => $message]);
    }

    /**
     * وضعیت برای نمایش: idle (هیچ نصبی ثبت نشده)، running، done، failed یا stale (در حال اجرا ولی بی‌صدا).
     *
     * @return array{status:string,step:int,label:string,percent:int,detail:string,error:?string,started_at:?int,updated_at:?int,steps:list<string>}
     */
    public function read(): array
    {
        $raw = is_file(self::path()) ? json_decode((string) file_get_contents(self::path()), true) : null;
        $raw = is_array($raw) ? $raw : [];
        $status = (string) ($raw['status'] ?? 'idle');
        $updated = isset($raw['updated_at']) ? (int) $raw['updated_at'] : null;
        $pid = (int) ($raw['pid'] ?? 0);
        $alive = self::alive($pid);
        if ($status === 'running' && $pid > 0 && ! $alive) {
            // پردازه‌ای که PID دارد ولی زنده نیست: نصب قطع شده، بدون انتظار
            $status = 'stale';
        } elseif ($status === 'running' && ! $alive && $updated !== null && time() - $updated > self::STALE_AFTER) {
            $status = 'stale';
        } elseif ($status === 'queued' && $updated !== null && time() - $updated > self::QUEUE_TIMEOUT) {
            $status = 'stale';
        }
        $step = min(max(0, (int) ($raw['step'] ?? 0)), count(self::STEPS) - 1);

        return [
            'status' => $status,
            'step' => $step,
            'label' => self::STEPS[$step][0],
            'percent' => min(100, max(0, (int) ($raw['percent'] ?? 0))),
            'detail' => (string) ($raw['detail'] ?? ''),
            'error' => isset($raw['error']) ? (string) $raw['error'] : null,
            'started_at' => isset($raw['started_at']) ? (int) $raw['started_at'] : null,
            'updated_at' => $updated,
            'steps' => array_column(self::STEPS, 0),
        ];
    }

    /** @param array<string,mixed> $changes */
    private function write(array $changes): void
    {
        $raw = is_file(self::path()) ? json_decode((string) file_get_contents(self::path()), true) : null;
        $data = [...(is_array($raw) ? $raw : []), ...$changes, 'updated_at' => time()];
        $tmp = self::path().'.tmp';
        file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE));
        rename($tmp, self::path());
    }
}
