<?php

declare(strict_types=1);

namespace App\Services\Notify;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Enums\ServiceStatus;
use App\Models\Service;
use App\Models\User;
use App\Services\Media\QrRenderer;
use App\Services\Vpn\CredentialService;
use App\Services\Vpn\ServiceManager;
use App\Telegram\Api\InputFile;
use App\Telegram\Api\TelegramClient;
use App\Telegram\Api\TelegramException;
use App\Telegram\Support\Btn;
use App\Telegram\Support\Screen;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/** پیام تحویل سرویس: مشخصات، لینک، کیوآر برندشده، کانفیگ و حساب نرم‌افزار اختصاصی. */
final class ServiceDelivery
{
    /** بیشتر از این تعداد، به‌جای چند عکس یک فایل فرستاده می‌شود. */
    private const MAX_CARDS = 3;

    public function __construct(private readonly Notifier $notifier, private readonly QrRenderer $qr, private readonly CredentialService $credentials, private readonly ServiceManager $manager) {}

    /** @param list<Service> $services */
    public function deliver(User $user, array $services): void
    {
        if (count($services) > self::MAX_CARDS) {
            $this->asFile($user, $services);

            return;
        }
        foreach ($services as $service) {
            $this->one($user, $service);
        }
    }

    public function one(User $user, Service $service): void
    {
        $service->loadMissing('server.location', 'product', 'bot');
        $this->notifier->user($user, fn (): Screen => $this->screen($service));
        // پیکربندی چندخطی (WireGuard و OpenVPN) در متن قابل استفاده نیست و به شکل فایل می‌رود
        foreach ($service->links ?? [] as $i => $link) {
            if (str_contains($link, "\n")) {
                $this->document($user, $link, self::fileName($service, $link, $i));
            }
        }
    }

    public function screen(Service $service): Screen
    {
        $link = $this->manager->publicLink($service);
        $configs = array_values(array_filter($service->links ?? [], fn (string $l): bool => ! str_contains($l, "\n")));
        $main = $link ?? $configs[0] ?? null;
        $account = $this->credentials->accountFor($service);
        $password = $account !== null ? $this->credentials->reveal($account) : null;
        $screen = Screen::make(bt('delivery.main', [
            'name' => $service->name, 'volume' => Fa::volume($service->volume_bytes), 'days' => Fa::days($service->days), 'location' => $service->server?->location?->label() ?? '—',
            'expire' => match (true) {
                $service->status === ServiceStatus::OnHold => bt('delivery.on_hold'),
                $service->expires_at === null => (string) __('bot.units.unlimited'),
                default => Jalali::format($service->expires_at),
            },
            'link' => new HtmlString($main !== null ? "\n\n".bt($link !== null ? 'delivery.link' : 'delivery.config', ['link' => $main]) : ''),
            'account' => new HtmlString($account !== null ? "\n\n".bt('delivery.account', ['username' => $account->username, 'password' => $password ?? bt('service.password_hidden')]) : ''),
        ]));

        return $screen->photo($main !== null ? $this->qr->branded($main, $service) : null)
            ->row($main !== null ? Btn::copy(bt($link !== null ? 'service.copy_link' : 'service.copy_config', ['number' => '']), $main) : null)
            ->row($account !== null ? Btn::copy(bt('service.copy_username'), $account->username) : null, $password !== null ? Btn::copy(bt('service.copy_password'), $password) : null)
            ->row(count($configs) > ($link === null ? 1 : 0) ? Btn::cb(bt('service.configs'), 'sc:'.$service->id) : null, Btn::cb(bt('service.tutorial'), 'h'))
            ->row(Btn::cb(bt('delivery.manage'), 'sv:'.$service->id, 'primary'), Btn::cb(bt('common.home'), 'menu'));
    }

    public static function fileName(Service $service, string $config, int $index = 0): string
    {
        $extension = str_contains($config, '[Interface]') ? 'conf' : (preg_match('/^\s*(client|remote )/m', $config) === 1 ? 'ovpn' : 'txt');

        // WireGuard نام فایل بلندتر از ۱۵ نویسه را قبول نمی‌کند
        return Str::limit(Str::slug($service->panel_username, '-') ?: 'vpn', 13, '').($index > 0 ? '-'.$index : '').'.'.$extension;
    }

    /** @param list<Service> $services */
    private function asFile(User $user, array $services): void
    {
        $lines = [];
        foreach ($services as $i => $service) {
            $account = $this->credentials->accountFor($service);
            $lines[] = '#'.($i + 1).' '.$service->name;
            $lines[] = $this->manager->publicLink($service) ?? implode("\n", $service->links ?? []);
            if ($account !== null) {
                $lines[] = $account->username.' : '.($this->credentials->reveal($account) ?? '');
            }
            $lines[] = '';
        }
        $this->document($user, implode("\n", $lines), 'services.txt');
        $this->notifier->user($user, fn (): Screen => Screen::make(bt('delivery.many', ['count' => Fa::digits(count($services))]))->row(Btn::cb(bt('common.my_services'), 's', 'primary')));
    }

    private function document(User $user, string $content, string $name): void
    {
        if ($user->has_blocked_bot || $user->telegram_id === null) {
            return;
        }
        try {
            TelegramClient::for($user->bot)->call('sendDocument', ['chat_id' => $user->telegram_id, 'document' => InputFile::contents($content, $name)]);
        } catch (TelegramException $e) {
            report($e);
        }
    }
}
