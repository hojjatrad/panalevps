<?php

declare(strict_types=1);

namespace Modules\PanelSsh;

use App\Panel\Field;
use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\PanelException;
use App\Vpn\Ssh\SshDriver;

/** OpenVPN با ساختار نصب‌کننده‌های رایج (easy-rsa و client-template.txt یا client-common.txt). */
final class OpenVpn extends SshDriver
{
    public static function key(): string
    {
        return 'openvpn';
    }

    public static function label(): string
    {
        return 'OpenVPN';
    }

    public static function color(): string
    {
        return '#ea580c';
    }

    public static function optionFields(): array
    {
        return [
            Field::text('easyrsa', 'مسیر easy-rsa')->ltr()->placeholder('/etc/openvpn/easy-rsa')->rules('regex:#^/[A-Za-z0-9/._\-]*$#')->help('خالی یعنی تشخیص خودکار'),
            Field::text('ccd', 'مسیر client-config-dir')->ltr()->default('/etc/openvpn/ccd')->rules('regex:#^/[A-Za-z0-9/._\-]*$#')->help('برای قطع موقت کاربر لازم است؛ همین مسیر باید در server.conf تعریف شده باشد.'),
        ];
    }

    public function installed(): bool
    {
        return $this->test('command -v openvpn') && $this->easyrsa() !== '';
    }

    public function createUser(UserSpec $spec): PanelUser
    {
        $name = $this->safe($spec->username);
        $dir = $this->easyrsa();
        $this->exec("cd {$dir} && (test -f pki/issued/{$name}.crt || EASYRSA_CERT_EXPIRE=3650 ./easyrsa --batch build-client-full {$name} nopass)");

        return $this->getUser($name);
    }

    public function getUser(string $id): PanelUser
    {
        $name = $this->safe($id);
        $dir = $this->easyrsa();
        if (! $this->test("test -f {$dir}/pki/issued/{$name}.crt")) {
            throw PanelException::notFound();
        }
        $template = $this->exec('for f in /etc/openvpn/client-template.txt /etc/openvpn/server/client-common.txt /etc/openvpn/client-common.txt; do test -f $f && cat $f && exit 0; done; exit 1');
        $tls = $this->exec('for f in /etc/openvpn/tls-crypt.key /etc/openvpn/server/tc.key /etc/openvpn/tls-auth.key; do test -f $f && echo "$f" && cat $f && exit 0; done; true');
        $config = $template."\n<ca>\n".$this->exec("cat {$dir}/pki/ca.crt")."\n</ca>\n<cert>\n".$this->exec("openssl x509 -in {$dir}/pki/issued/{$name}.crt")."\n</cert>\n<key>\n".$this->exec("cat {$dir}/pki/private/{$name}.key")."\n</key>\n";
        if ($tls !== '') {
            [$path, $key] = explode("\n", $tls, 2);
            $tag = str_contains($path, 'auth') ? 'tls-auth' : 'tls-crypt';
            $config .= ($tag === 'tls-auth' ? "key-direction 1\n" : '')."<{$tag}>\n{$key}\n</{$tag}>\n";
        }

        return new PanelUser(id: $name, username: $name, status: $this->test('grep -qx disable '.$this->ccd().'/'.$name) ? 'disabled' : 'active', links: [$config]);
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        $file = $this->ccd().'/'.$this->safe($id);
        $this->exec($enabled ? "rm -f {$file}" : "mkdir -p {$this->ccd()} && echo disable > {$file}");
    }

    public function deleteUser(string $id): void
    {
        $name = $this->safe($id);
        $dir = $this->easyrsa();
        $this->exec("cd {$dir} && ./easyrsa --batch revoke {$name} && EASYRSA_CRL_DAYS=3650 ./easyrsa gen-crl && for d in /etc/openvpn /etc/openvpn/server; do test -f \$d/crl.pem && cp pki/crl.pem \$d/crl.pem && chmod 644 \$d/crl.pem; done; rm -f {$this->ccd()}/{$name}; true");
    }

    public function capabilities(): array
    {
        return [...parent::capabilities(), 'revoke' => false];
    }

    private function ccd(): string
    {
        return rtrim((string) $this->server->option('ccd', '/etc/openvpn/ccd'), '/');
    }

    private function easyrsa(): string
    {
        $configured = rtrim((string) $this->server->option('easyrsa', ''), '/');

        return $configured !== '' ? $configured : $this->ssh()->run('for d in /etc/openvpn/easy-rsa /etc/openvpn/server/easy-rsa; do test -x $d/easyrsa && echo $d && exit 0; done; true')['output'];
    }
}
