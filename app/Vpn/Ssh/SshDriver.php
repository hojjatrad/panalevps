<?php

declare(strict_types=1);

namespace App\Vpn\Ssh;

use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\Driver;
use App\Vpn\PanelException;

/** پایه سرویس‌هایی که پنل وب ندارند و با SSH مدیریت می‌شوند. حجم و زمان این سرویس‌ها را ربات کنترل می‌کند. */
abstract class SshDriver extends Driver
{
    private ?SshClient $client = null;

    abstract public function installed(): bool;

    public static function authMethods(): array
    {
        return ['ssh'];
    }

    public function authenticate(): void
    {
        if (! $this->installed()) {
            throw new PanelException('missing', static::label().' روی این سرور پیدا نشد.', 'ابتدا سرویس را روی سرور نصب و اجرا کنید.');
        }
    }

    public function capabilities(): array
    {
        return ['read' => true, 'list' => false, 'create' => true, 'update' => true, 'toggle' => true, 'delete' => true, 'usage' => false, 'reset' => false, 'subscription' => false, 'links' => true, 'revoke' => true, 'device_limit' => false, 'on_hold' => false];
    }

    public function enforcesLimits(): bool
    {
        return false;
    }

    public function updateUser(string $id, UserSpec $spec): PanelUser
    {
        $this->setEnabled($id, $spec->enabled);

        return $this->getUser($id);
    }

    protected function ssh(): SshClient
    {
        return $this->client ??= app()->makeWith(SshClient::class, ['credentials' => $this->server->credentials ?? [], 'knownFingerprint' => $this->server->option('ssh_fingerprint')]);
    }

    protected function exec(string $command, ?string $stdin = null): string
    {
        $result = $this->ssh()->run($command, $stdin);
        if ($result['code'] !== 0) {
            throw new PanelException('command', 'اجرای دستور روی سرور ناموفق بود: '.mb_substr($result['output'], 0, 160), 'دسترسی کاربر SSH (root یا sudo بدون رمز) و نصب بودن سرویس را بررسی کنید.');
        }

        return $result['output'];
    }

    protected function test(string $command): bool
    {
        return $this->ssh()->run($command)['code'] === 0;
    }

    protected function host(): string
    {
        return (string) ($this->server->option('host') ?: $this->credential('ssh_host'));
    }

    /** نام کاربر در مسیر فایل و دستور می‌آید؛ فقط نویسه‌های امن پذیرفته می‌شود. */
    protected function safe(string $name): string
    {
        if (! preg_match('/^[A-Za-z0-9_\-]{1,48}$/', $name)) {
            throw new PanelException('input', 'نام کاربری برای این سرویس معتبر نیست.');
        }

        return $name;
    }
}
