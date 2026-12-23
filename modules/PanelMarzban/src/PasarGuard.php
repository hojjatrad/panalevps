<?php

declare(strict_types=1);

namespace Modules\PanelMarzban;

use App\Vpn\Data\PanelUser;
use App\Vpn\Data\UserSpec;
use App\Vpn\Detect\ProbeResults;
use App\Vpn\PanelException;
use Illuminate\Http\Client\PendingRequest;

/** پاسارگارد: ادامه‌دهنده مرزبان با گروه به‌جای Inbound و محدودیت دستگاه (HWID). */
final class PasarGuard extends Marzban
{
    public static function key(): string
    {
        return 'pasarguard';
    }

    public static function label(): string
    {
        return 'PasarGuard (پاسارگارد)';
    }

    public static function color(): string
    {
        return '#8b5cf6';
    }

    public static function optionFields(): array
    {
        return [];
    }

    public static function fingerprint(ProbeResults $probes): int
    {
        return $probes->status('api/admin/token') === 405 && $probes->status('api/groups') === 401 ? 97 : 0;
    }

    public function capabilities(): array
    {
        return [...parent::capabilities(), 'links' => false, 'device_limit' => true];
    }

    public function structure(): array
    {
        $groups = array_map(fn (array $g): array => ['id' => (int) $g['id'], 'name' => (string) $g['name'], 'protocol' => count($g['inbound_tags'] ?? []).' inbound', 'enabled' => ! ($g['is_disabled'] ?? false)], $this->groups());

        return ['inbounds' => $groups, 'nodes' => [], 'label' => 'گروه'];
    }

    public function createUser(UserSpec $spec): PanelUser
    {
        $groups = array_map('intval', $spec->inbounds) ?: array_column(array_filter($this->groups(), fn (array $g): bool => ! ($g['is_disabled'] ?? false)), 'id');
        if ($groups === []) {
            throw new PanelException('not_found', 'هیچ گروه فعالی روی پنل نیست.', 'در پنل پاسارگارد یک گروه بسازید و Inboundها را به آن وصل کنید.');
        }

        return $this->toUser($this->api('POST', 'api/user', array_filter([
            'username' => $spec->username, 'group_ids' => $groups, 'proxy_settings' => $spec->keep['proxy_settings'] ?? null, 'note' => mb_substr($spec->note, 0, 480), 'data_limit_reset_strategy' => 'no_reset', ...$this->limits($spec), 'status' => $spec->onHold ? 'on_hold' : 'active',
        ], fn ($v): bool => $v !== null)));
    }

    public function setEnabled(string $id, bool $enabled): void
    {
        try {
            $this->api('PUT', $this->userPath($id).'/disabled', ['disabled' => ! $enabled]);
        } catch (PanelException $e) {
            if ($e->kind !== 'not_found') {
                throw $e;
            }
            parent::setEnabled($id, $enabled); // نسخه‌های قدیمی‌تر این مسیر را ندارند
        }
    }

    protected function limits(UserSpec $spec): array
    {
        return [...parent::limits($spec), ...($spec->deviceLimit > 0 ? ['hwid_limit' => $spec->deviceLimit] : [])];
    }

    protected function authorized(): PendingRequest
    {
        // کلید API در هدر خودش فرستاده می‌شود، نه به شکل Bearer
        return $this->credential('api_key') !== '' ? $this->http()->withHeaders(['X-Api-Key' => $this->credential('api_key')]) : parent::authorized();
    }

    /** @return list<array<string,mixed>> */
    private function groups(): array
    {
        return array_values((array) ($this->api('GET', 'api/groups')['groups'] ?? []));
    }

    protected function toUser(array $u): PanelUser
    {
        $user = parent::toUser($u);

        return new PanelUser($user->id, $user->username, $user->status, $user->usedBytes, $user->volumeBytes, $user->expiresAt, $user->subscriptionUrl, [], $user->onlineAt, ['keep' => array_filter(['proxy_settings' => $u['proxy_settings'] ?? null]), 'inbounds' => $u['group_ids'] ?? []]);
    }
}
