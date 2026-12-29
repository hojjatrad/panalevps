<?php

declare(strict_types=1);

namespace App\Http\Controllers\Panel;

use App\Core\Environment\Environment;
use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Exceptions\ShopException;
use App\Models\Backup;
use App\Models\SystemUpdate;
use App\Services\ActivityLogger;
use App\Services\System\BackupService;
use App\Services\System\HealthService;
use App\Services\System\UpdateProgress;
use App\Services\System\UpdateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class SystemController extends Controller
{
    public function health(HealthService $health): Response
    {
        $this->needWhole('system.view');

        return Inertia::render('System/Health', ['checks' => $health->checks(), 'info' => $health->info(), 'requirements' => Environment::requirements(), 'cron' => Environment::cronCommand(), 'log' => Inertia::defer(fn (): array => $health->log()), 'can_edit' => $this->admin()->allowed('system.edit')]);
    }

    public function clear(): RedirectResponse
    {
        $this->needWhole('system.edit');
        Artisan::call('optimize:clear');
        Cache::flush();

        return back()->with('message', 'کش پاک شد.');
    }

    public function backups(): Response
    {
        $this->needWhole('system.view');

        return Inertia::render('System/Backups', [
            'rows' => Backup::query()->latest('id')->limit(100)->get()->map(fn (Backup $b): array => ['id' => $b->id, 'file' => $b->file, 'type' => ['manual' => 'دستی', 'auto' => 'خودکار', 'before_restore' => 'پیش از بازگردانی', 'before_update' => 'پیش از آپدیت'][$b->type] ?? $b->type, 'size' => Fa::bytes($b->size), 'date' => Jalali::format($b->created_at), 'encrypted' => (bool) ($b->meta['encrypted'] ?? false), 'version' => $b->meta['version'] ?? '', 'exists' => is_file(BackupService::directory().'/'.basename($b->file))])->all(),
            'settings' => ['enabled' => (bool) setting('backup.enabled', true), 'hours' => (int) setting('backup.hours', 24), 'chat' => (string) setting('backup.chat', ''), 'password' => trim((string) setting('backup.password', '')) !== ''],
            'can_edit' => $this->admin()->allowed('system.edit'), 'owner' => $this->admin()->isSuper(), 'max_upload' => (string) ini_get('upload_max_filesize'),
        ]);
    }

    public function backup(BackupService $backups): RedirectResponse
    {
        $this->needWhole('system.edit');
        set_time_limit(600);
        $backup = $backups->create('manual');

        return back()->with('message', 'بکاپ ساخته شد ('.Fa::bytes($backup->size).').');
    }

    /** بکاپ همه داده‌ها و کلیدها را دارد؛ دانلود، حذف و بازگردانی فقط با مدیر کل است. */
    public function download(int $id, BackupService $backups, ActivityLogger $activity): BinaryFileResponse
    {
        $this->super();
        $backup = Backup::query()->findOrFail($id);
        abort_unless(is_file($backups->path($backup)), 404);
        $activity->write('backup_downloaded', null, null, ['file' => $backup->file]);

        return response()->download($backups->path($backup));
    }

    public function send(int $id, BackupService $backups): RedirectResponse
    {
        $this->super();
        set_time_limit(600);
        if (trim((string) setting('backup.chat', '')) === '') {
            throw new ShopException('اول در تنظیمات بکاپ، آیدی کانال خصوصی را وارد کنید.');
        }
        if (! $backups->sendToTelegram(Backup::query()->findOrFail($id))) {
            throw new ShopException('ارسال نشد. بکاپ باید رمز داشته باشد و ربات باید ادمین کانال باشد.');
        }

        return back()->with('message', 'بکاپ به تلگرام فرستاده شد.');
    }

    public function removeBackup(int $id, BackupService $backups): RedirectResponse
    {
        $this->super();
        $backups->remove(Backup::query()->findOrFail($id));

        return back()->with('message', 'بکاپ حذف شد.');
    }

    /** بازگردانی از فهرست یا فایل آپلودشده؛ رمز مدیر دوباره پرسیده می‌شود. */
    public function restore(Request $request, BackupService $backups, ActivityLogger $activity): RedirectResponse
    {
        $this->super();
        $data = $request->validate(['id' => ['nullable', 'integer'], 'file' => ['nullable', 'file', 'extensions:zip'], 'password' => ['nullable', 'string', 'max:200'], 'current' => ['required', 'current_password:admin']], [], ['file' => 'فایل بکاپ', 'current' => 'رمز شما']);
        $path = isset($data['id']) ? $backups->path(Backup::query()->findOrFail((int) $data['id'])) : (string) $request->file('file')?->getRealPath();
        if ($path === '' || ! is_file($path)) {
            throw new ShopException('یک بکاپ انتخاب یا آپلود کنید.');
        }
        set_time_limit(1800);
        $backups->restore($path, (string) ($data['password'] ?? ''));
        $activity->write('restored_backup', null, null, ['file' => basename($path)]);
        // مدیران هم از بکاپ آمده‌اند؛ نشست فعلی شاید دیگر معتبر نباشد
        Auth::guard('admin')->logout();
        $request->session()->invalidate();

        return redirect()->route('panel.login')->with('login_message', 'بازگردانی کامل شد. با حساب داخل بکاپ وارد شوید.');
    }

    public function updates(Request $request, UpdateService $updates, UpdateProgress $progress): Response
    {
        $this->needWhole('system.view');

        return Inertia::render('System/Updates', [
            'release' => $updates->check($request->boolean('fresh')), 'channel' => config('platform.update.channel'), 'signed' => trim((string) config('platform.update.public_key')) !== '', 'progress' => $progress->read(),
            'history' => SystemUpdate::query()->latest('id')->limit(20)->get()->map(fn (SystemUpdate $u): array => ['id' => $u->id, 'from' => $u->from_version, 'to' => $u->to_version, 'status' => $u->status, 'log' => $u->log, 'date' => Jalali::format($u->created_at)])->all(),
            'owner' => $this->admin()->isSuper(), 'command' => UpdateService::command(),
        ]);
    }

    /** وضعیت زنده نصب به‌روزرسانی برای نوار پیشرفت؛ در حالت تعمیر هم در دسترس است (در bootstrap/app.php). */
    public function updateProgress(UpdateProgress $progress): JsonResponse
    {
        $this->needWhole('system.view');

        return response()->json($progress->read())->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, UpdateService $updates, UpdateProgress $progress): RedirectResponse
    {
        $this->super();
        $request->validate(['file' => ['nullable', 'file', 'extensions:zip', 'max:204800'], 'current' => ['required', 'current_password:admin']], [], ['file' => 'بسته', 'current' => 'رمز شما']);
        if (in_array($progress->read()['status'], ['running', 'queued'], true)) {
            throw new ShopException('یک به‌روزرسانی دیگر در حال اجراست.');
        }
        $file = $request->file('file');
        $zip = null;
        if ($file !== null) {
            // فایل آپلودی به پوشه‌ی موقت منتقل می‌شود تا پردازه‌ی جدا به آن دسترسی داشته باشد
            $zip = storage_path('app/tmp/upload-'.Str::lower(Str::random(10)).'.zip');
            File::ensureDirectoryExists(dirname($zip), 0750);
            copy((string) $file->getRealPath(), $zip);
        }

        if (! function_exists('proc_open') || Environment::phpBinary() === '') {
            // هاستی که پردازه‌ی جدا ندارد: نصب در همین درخواست، مثل قبل
            set_time_limit(1800);
            ignore_user_abort(true);
            try {
                $update = $zip !== null ? $updates->installFromFile($zip) : $updates->install();
            } finally {
                $zip !== null && File::delete($zip);
            }

            return redirect()->route('panel.updates')->with('message', 'نسخه '.$update->to_version.' نصب شد.');
        }

        $progress->queue();
        try {
            UpdateService::spawn($zip);
        } catch (Throwable $e) {
            report($e);
            $progress->fail('اجرای نصب در پس‌زمینه ممکن نیست: '.Str::limit($e->getMessage(), 200));
            $zip !== null && File::delete($zip);

            throw new ShopException('اجرای نصب در پس‌زمینه ممکن نیست؛ دستور panel:update را روی سرور اجرا کنید.');
        }

        return redirect()->route('panel.updates')->with('message', 'نصب شروع شد؛ پیشرفت در همین صفحه نمایش داده می‌شود.');
    }

    /** نصب قطع‌شده را پاک می‌کند و در صورت مانده بودن حالت تعمیر، سایت را بالا می‌آورد. */
    public function resetUpdate(UpdateProgress $progress): RedirectResponse
    {
        $this->super();
        $status = $progress->read()['status'];
        if (! in_array($status, ['stale', 'failed', 'queued'], true)) {
            throw new ShopException('نصبی که قطع شده باشد وجود ندارد؛ نصب در حال اجراست یا تمام شده است.');
        }
        Artisan::call('up');
        Cache::lock('system-update', 1800)->forceRelease();
        $progress->reset();

        return redirect()->route('panel.updates')->with('message', 'وضعیت نصب پاک شد و سایت دوباره باز است. می‌توانید دوباره نصب کنید.');
    }

    private function super(): void
    {
        $this->needWhole('system.edit');
        abort_unless($this->admin()->isSuper(), 403, 'این کار فقط برای مدیر کل است.');
    }
}
