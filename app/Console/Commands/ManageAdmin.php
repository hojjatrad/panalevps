<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Admin;
use App\Models\Role;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** ساخت مدیر کل یا بازیابی دسترسی از خط فرمان، وقتی رمز یا گوشی ورود دومرحله‌ای گم شده است. */
final class ManageAdmin extends Command
{
    protected $signature = 'panel:admin {email : نام کاربری یا ایمیل} {--name=مدیر کل} {--password= : خالی یعنی رمز تصادفی} {--telegram= : آیدی عددی تلگرام}';

    protected $description = 'ساخت مدیر کل یا تغییر رمز و خاموش کردن ورود دومرحله‌ای یک مدیر';

    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->argument('email')));
        $password = (string) $this->option('password') ?: Str::password(14, symbols: false);
        if (mb_strlen($password) < 10) {
            $this->error('رمز باید حداقل ۱۰ نویسه باشد.');

            return self::FAILURE;
        }
        $admin = Admin::query()->withTrashed()->where('email', $email)->first();
        $values = ['password' => $password, 'two_factor_secret' => null, 'two_factor_recovery' => null, 'two_factor_at' => null, 'two_factor_counter' => 0, 'is_active' => true, 'allowed_ips' => null, ...($this->option('telegram') !== null ? ['telegram_id' => (int) $this->option('telegram')] : [])];
        if ($admin !== null) {
            $admin->trashed() && $admin->restore();
            $admin->forceFill($values)->save();
            $this->info('رمز تازه تنظیم و ورود دومرحله‌ای خاموش شد.');
        } else {
            $role = Role::query()->where('slug', 'super')->value('id');
            if ($role === null) {
                $this->error('نقش مدیر کل وجود ندارد. اول php artisan db:seed را اجرا کنید.');

                return self::FAILURE;
            }
            (new Admin)->forceFill([...$values, 'role_id' => $role, 'name' => (string) $this->option('name'), 'email' => $email])->save();
            $this->info('مدیر کل ساخته شد.');
        }
        $this->line('ورود: '.route('panel.login'));
        $this->line('نام کاربری: '.$email);
        $this->option('password') === null && $this->line('رمز: '.$password);

        return self::SUCCESS;
    }
}
