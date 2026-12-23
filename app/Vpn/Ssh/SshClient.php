<?php

declare(strict_types=1);

namespace App\Vpn\Ssh;

use App\Vpn\PanelException;
use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SSH2;
use Throwable;

/** اتصال SSH با تأیید کلید سرور؛ اثر انگشت در اولین اتصال ذخیره و بعد از آن بررسی می‌شود. */
class SshClient
{
    private ?SSH2 $ssh = null;

    /** @param array<string,mixed> $credentials */
    public function __construct(private readonly array $credentials, private readonly ?string $knownFingerprint = null) {}

    public function fingerprint(): string
    {
        return hash('sha256', (string) $this->connection()->getServerPublicHostKey());
    }

    /** @return array{output:string,code:int} */
    public function run(string $command, ?string $stdin = null): array
    {
        $ssh = $this->connection();
        $ssh->setTimeout(40);
        if ($stdin !== null) {
            // ورودی از طریق base64 فرستاده می‌شود تا رمزها در لیست پردازش‌ها و لاگ دیده نشوند
            $command = 'echo '.escapeshellarg(base64_encode($stdin)).' | base64 -d | '.$command;
        }
        $root = ($this->credentials['ssh_user'] ?? 'root') === 'root';
        $output = (string) $ssh->exec(($root ? '' : 'sudo -n ').'sh -c '.escapeshellarg($command));

        return ['output' => trim($output), 'code' => (int) $ssh->getExitStatus()];
    }

    private function connection(): SSH2
    {
        if ($this->ssh !== null) {
            return $this->ssh;
        }
        $host = (string) ($this->credentials['ssh_host'] ?? '');
        try {
            $ssh = new SSH2($host, (int) ($this->credentials['ssh_port'] ?? 22) ?: 22, 10);
            $key = $ssh->getServerPublicHostKey();
            if ($key === false) {
                throw new PanelException('refused', 'اتصال SSH برقرار نشد.', 'آی‌پی، پورت SSH و فایروال را بررسی کنید.');
            }
            if ($this->knownFingerprint !== null && ! hash_equals($this->knownFingerprint, hash('sha256', (string) $key))) {
                throw new PanelException('hostkey', 'کلید SSH سرور عوض شده است.', 'اگر سرور را دوباره نصب کرده‌اید، اتصال را از فرم سرور دوباره تأیید کنید. در غیر این صورت ممکن است کسی در مسیر باشد.');
            }
            $secret = ! empty($this->credentials['ssh_key']) ? PublicKeyLoader::loadPrivateKey((string) $this->credentials['ssh_key'], (string) ($this->credentials['ssh_password'] ?? '')) : (string) ($this->credentials['ssh_password'] ?? '');
            if (! $ssh->login((string) ($this->credentials['ssh_user'] ?? 'root') ?: 'root', $secret)) {
                throw PanelException::auth('SSH');
            }
        } catch (PanelException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw PanelException::connection($e);
        }

        return $this->ssh = $ssh;
    }
}
