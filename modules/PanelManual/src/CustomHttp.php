<?php

declare(strict_types=1);

namespace Modules\PanelManual;

use App\Panel\Field;
use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\Driver;
use App\Vpn\PanelException;

/** درایور بدون کدنویسی: مدیر مسیر، بدنه و محل هر فیلد در پاسخ را تعریف می‌کند. */
final class CustomHttp extends Driver
{
    public static function key(): string
    {
        return 'custom';
    }

    public static function label(): string
    {
        return 'درایور سفارشی (بدون کدنویسی)';
    }

    public static function color(): string
    {
        return '#475569';
    }

    public static function authMethods(): array
    {
        return ['api_key', 'password'];
    }

    public static function optionFields(): array
    {
        $method = ['POST' => 'POST', 'PUT' => 'PUT', 'PATCH' => 'PATCH', 'GET' => 'GET', 'DELETE' => 'DELETE'];
        $vars = 'متغیرها: {id} {username} {volume_bytes} {volume_gb} {expire_ts} {expire_iso} {days} {enabled}';

        return [
            Field::text('auth_header', 'هدر احراز هویت')->ltr()->default('Authorization: Bearer {api_key}')->help('می‌توانید {api_key}، {username} و {password} را به‌کار ببرید.')->tab('درایور سفارشی'),
            Field::text('test_path', 'مسیر تست اتصال (GET)')->ltr()->placeholder('/api/status')->tab('درایور سفارشی'),
            Field::select('create_method', 'متد ساخت', $method)->default('POST')->tab('درایور سفارشی'),
            Field::text('create_path', 'مسیر ساخت کاربر')->ltr()->placeholder('/api/users')->tab('درایور سفارشی'),
            Field::textarea('create_body', 'بدنه JSON ساخت')->ltr()->placeholder('{"name":"{username}","limit":{volume_bytes}}')->help($vars)->tab('درایور سفارشی'),
            Field::text('read_path', 'مسیر خواندن کاربر (GET)')->ltr()->placeholder('/api/users/{id}')->tab('درایور سفارشی'),
            Field::select('update_method', 'متد ویرایش', $method)->default('PUT')->tab('درایور سفارشی'),
            Field::text('update_path', 'مسیر ویرایش')->ltr()->placeholder('/api/users/{id}')->tab('درایور سفارشی'),
            Field::textarea('update_body', 'بدنه JSON ویرایش')->ltr()->help($vars)->tab('درایور سفارشی'),
            Field::text('delete_path', 'مسیر حذف (DELETE)')->ltr()->placeholder('/api/users/{id}')->tab('درایور سفارشی'),
            Field::text('map_id', 'محل شناسه در پاسخ')->ltr()->default('id')->help('با نقطه؛ مثل data.user.id')->tab('محل فیلدها'),
            Field::text('map_link', 'محل لینک یا کانفیگ')->ltr()->default('subscription_url')->tab('محل فیلدها'),
            Field::text('map_used', 'محل مصرف (بایت)')->ltr()->default('used')->tab('محل فیلدها'),
            Field::text('map_enabled', 'محل وضعیت فعال')->ltr()->default('enabled')->tab('محل فیلدها'),
        ];
    }

    public function authenticate(): void
    {
        $path = (string) $this->server->option('test_path', '');
        if ($path !== '') {
            $this->call('GET', $path);
        }
    }

    public function capabilities(): array
    {
        $has = fn (string $key): bool => (string) $this->server->option($key, '') !== '';

        return ['read' => $has('read_path'), 'list' => false, 'create' => $has('create_path'), 'update' => $has('update_path'), 'toggle' => $has('update_path'), 'delete' => $has('delete_path'), 'usage' => $has('read_path') && $has('map_used'), 'reset' => false, 'subscription' => true, 'links' => true, 'revoke' => false, 'device_limit' => false, 'on_hold' => false];
    }

    public function enforcesLimits(): bool
    {
        return false;
    }

    public function createUser(UserSpec $spec): PanelUser
    {
        return $this->toUser($this->call((string) $this->server->option('create_method', 'POST'), $this->path('create_path'), $this->body('create_body', $spec)), $spec->username);
    }

    public function getUser(string $id): PanelUser
    {
        return $this->toUser($this->call('GET', $this->path('read_path', $id)), $id, $id);
    }

    public function updateUser(string $id, UserSpec $spec): PanelUser
    {
        return $this->toUser($this->call((string) $this->server->option('update_method', 'PUT'), $this->path('update_path', $id), $this->body('update_body', $spec, $id)), $spec->username, $id);
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        // چون بدنه ویرایش همه مقدارها را لازم دارد، ServiceManager از updateUser استفاده می‌کند
        throw PanelException::unsupported('تغییر وضعیت جداگانه');
    }

    public function deleteUser(string $id): void
    {
        $this->call('DELETE', $this->path('delete_path', $id));
    }

    private function path(string $key, string $id = ''): string
    {
        $path = (string) $this->server->option($key, '');
        if ($path === '') {
            throw PanelException::unsupported($key);
        }

        return ltrim(str_replace('{id}', rawurlencode($id), $path), '/');
    }

    /** @return array<string,mixed> */
    private function body(string $key, UserSpec $spec, string $id = ''): array
    {
        // مقدار متنی JSON-encode می‌شود تا نام کاربری نتواند ساختار بدنه را بشکند
        $string = fn (string $v): string => substr((string) json_encode($v), 1, -1);
        $json = strtr((string) $this->server->option($key, ''), [
            '{id}' => $string($id), '{username}' => $string($spec->username), '{volume_bytes}' => (string) $spec->volumeBytes, '{volume_gb}' => (string) round($spec->volumeBytes / 1024 ** 3, 3),
            '{expire_ts}' => (string) ($spec->expiresAt?->getTimestamp() ?? 0), '{expire_iso}' => (string) $spec->expiresAt?->toIso8601ZuluString(), '{days}' => (string) $spec->days, '{enabled}' => $spec->enabled ? 'true' : 'false',
        ]);
        $body = json_decode($json === '' ? '{}' : $json, true);
        if (! is_array($body)) {
            throw new PanelException('input', 'بدنه JSON درایور سفارشی معتبر نیست.', 'کوتیشن و ویرگول‌ها را بررسی کنید.');
        }

        return $body;
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<mixed>
     */
    private function call(string $method, string $path, array $data = []): array
    {
        $header = strtr((string) $this->server->option('auth_header', 'Authorization: Bearer {api_key}'), ['{api_key}' => $this->credential('api_key'), '{username}' => $this->credential('username'), '{password}' => $this->credential('password')]);
        [$name, $value] = array_pad(array_map('trim', explode(':', $header, 2)), 2, '');

        return (array) $this->ensureOk($this->send($this->http()->withHeaders([$name => $value]), $method, ltrim($path, '/'), $data))->json();
    }

    /** @param array<mixed> $json */
    private function toUser(array $json, string $username, string $id = ''): PanelUser
    {
        $get = fn (string $key): mixed => data_get($json, (string) $this->server->option($key, ''));
        $link = $get('map_link');
        $links = array_values(array_filter((array) $link, 'is_string'));
        $isUrl = count($links) === 1 && preg_match('#^https?://#', $links[0]) === 1;

        return new PanelUser(
            id: $id !== '' ? $id : (string) ($get('map_id') ?? $username), username: $username, status: $get('map_enabled') === false ? 'disabled' : 'active', usedBytes: (int) $get('map_used'), subscriptionUrl: $isUrl ? $links[0] : null, links: $isUrl ? [] : $links,
        );
    }
}
