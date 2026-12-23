<?php

declare(strict_types=1);

namespace Modules\PanelXui;

use App\Vpn\Detect\ProbeResults;

/** X-UI نسخه علیرضا (alireza0/x-ui). */
final class AlirezaXui extends XuiDriver
{
    public static function key(): string
    {
        return 'x-ui-alireza';
    }

    public static function label(): string
    {
        return 'X-UI (علیرضا)';
    }

    public static function color(): string
    {
        return '#14b8a6';
    }

    public static function probes(): array
    {
        return ['xui/API/inbounds/', 'login', ''];
    }

    public static function fingerprint(ProbeResults $probes): int
    {
        $score = in_array($probes->status('xui/API/inbounds/'), [307, 401], true) ? 70 : 0;

        return $score + (str_contains(strtolower($probes->body('')), 'alireza') ? 25 : 0);
    }

    protected function inboundsPath(): string
    {
        return 'xui/API/inbounds';
    }

    protected function listPath(): string
    {
        return 'xui/API/inbounds/';
    }

    protected function settingsPath(): string
    {
        return 'xui/setting/defaultSettings';
    }

    protected function statusPath(): string
    {
        return 'xui/API/server/status';
    }
}
