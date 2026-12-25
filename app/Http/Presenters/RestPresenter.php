<?php

declare(strict_types=1);

namespace App\Http\Presenters;

use App\Models\Order;
use App\Models\Service;
use App\Models\User;
use App\Panel\Column;
use App\Panel\Field;
use App\Panel\Resource;
use App\Panel\ResourceManager;
use App\Services\Integrations\ExternalShop;
use App\Services\Vpn\CredentialService;
use Illuminate\Database\Eloquent\Model;

/** شکل پاسخ‌های REST API. ستون‌ها و فیلدها از تعریف همان بخش پنل خوانده می‌شوند. */
final class RestPresenter
{
    public function __construct(private readonly ResourceManager $manager, private readonly ClientPresenter $present, private readonly CredentialService $credentials) {}

    /** @return array<string,mixed> */
    public function record(Resource $resource, Model $record, bool $fields = true): array
    {
        $out = ['id' => $record->getKey(), 'title' => $resource->title($record)];
        if ($resource::toggleable()) {
            $out['is_active'] = (bool) $record->getAttribute('is_active');
        }
        $out['info'] = (object) $this->info($resource, $record);
        if ($fields) {
            $out['fields'] = (object) $this->manager->values($resource, $record);
        }
        foreach (['created_at', 'updated_at', 'deleted_at'] as $column) {
            if (array_key_exists($column, $record->getAttributes())) {
                $out[$column] = ClientPresenter::time($record->getAttribute($column));
            }
        }

        return $out;
    }

    /** @return array<string,mixed> */
    private function info(Resource $resource, Model $record): array
    {
        $out = [];
        foreach ($resource->columns() as $column) {
            $out[$column->name] = $column->plain($record);
        }

        return $out;
    }

    /**
     * راهنمای یک بخش: فیلدها، فیلترها و عملیات همراه گزینه‌های واقعی؛ برای ساختن فرم در سیستم دیگر.
     *
     * @return array<string,mixed>
     */
    public function section(Resource $resource): array
    {
        $schema = $this->manager->schema($resource);

        return [
            'key' => $schema['key'], 'label' => $schema['label'], 'plural' => $schema['plural'], 'can' => array_intersect_key($schema['can'], array_flip(['create', 'edit', 'toggle', 'delete'])),
            'fields' => array_map(fn (Field $f): array => array_intersect_key($f->toArray(), array_flip(['type', 'name', 'label', 'required', 'help', 'suffix', 'default', 'options'])), $resource->fields(null)),
            'columns' => array_map(fn (Column $c): array => ['name' => $c->name, 'label' => $c->label, 'type' => $c->type, 'sortable' => $c->sortColumn() !== null], $resource->columns()),
            'filters' => $schema['filters'], 'actions' => array_map(fn (array $a): array => ['key' => $a['key'], 'label' => $a['label'], 'confirm' => $a['confirm'], 'fields' => array_map(fn (array $f): array => array_intersect_key($f, array_flip(['type', 'name', 'label', 'required', 'help', 'options'])), $a['fields'])], $schema['actions']),
        ];
    }

    /** @return array<string,mixed> */
    public function customer(User $user): array
    {
        return ['id' => (string) $user->external_id, 'name' => $user->displayName(), 'phone' => $user->phone, 'balance' => $user->balance, 'telegram_id' => $user->telegram_id !== null ? (string) $user->telegram_id : null, 'bot_link' => ExternalShop::botLink($user), 'created_at' => ClientPresenter::time($user->created_at)];
    }

    /**
     * سفارش همراه سرویس‌های آن؛ لینک، کانفیگ و اطلاعات ورود نرم‌افزار آماده نمایش به مشتری است.
     *
     * @return array<string,mixed>
     */
    public function order(Order $order): array
    {
        $services = $order->type->value === 'new' ? Service::query()->with('server.location', 'product', 'user')->where('order_id', $order->id)->orderBy('id')->get() : collect($order->service !== null ? [$order->service->loadMissing('server.location', 'product', 'user')] : []);

        return [
            ...$this->present->order($order), 'ref' => ExternalShop::ref($order), 'customer' => $order->user->external_id !== null ? $this->customer($order->user) : null,
            'note' => match (true) {
                $order->error === 'reseller_balance' => 'منتظر شارژ کیف پول نماینده است.', $order->status->value === 'processing' => 'سرور هنوز پاسخ نداده است و دوباره تلاش می‌شود.', default => null,
            },
            'services' => $order->status->value === 'completed' ? $services->map(fn (Service $s): array => $this->service($s))->values()->all() : [],
        ];
    }

    /** @return array<string,mixed> */
    public function service(Service $service): array
    {
        $account = $this->credentials->accountFor($service) ?? $this->credentials->ensure($service);

        return [
            ...$this->present->serviceDetail($service), 'customer' => $service->user->external_id, 'configs' => in_array($service->status->value, ['active', 'on_hold'], true) ? $this->present->configs($service) : [],
            'account' => $account !== null ? ['username' => $account->username, 'password' => $this->credentials->reveal($account), 'active' => $account->is_active] : null,
        ];
    }
}
