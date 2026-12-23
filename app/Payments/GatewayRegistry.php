<?php

declare(strict_types=1);

namespace App\Payments;

use App\Models\PaymentMethod;
use InvalidArgumentException;

final class GatewayRegistry
{
    /** @var array<string, class-string<Gateway>> */
    private array $gateways = [];

    /** @param class-string $class */
    public function register(string $class, string $module): void
    {
        if (! is_subclass_of($class, Gateway::class)) {
            throw new InvalidArgumentException("کلاس {$class} در ماژول {$module} از Gateway ارث نبرده است.");
        }
        $this->gateways[$class::key()] = $class;
    }

    /** @return array<string, class-string<Gateway>> */
    public function all(): array
    {
        return $this->gateways;
    }

    /** @return array<string,string> */
    public function options(): array
    {
        return array_map(fn (string $class): string => $class::label(), $this->gateways);
    }

    public function has(string $key): bool
    {
        return isset($this->gateways[$key]);
    }

    public function for(PaymentMethod $method): Gateway
    {
        $class = $this->gateways[$method->gateway] ?? throw new GatewayException("درگاه «{$method->gateway}» فعال نیست.");

        return new $class($method);
    }
}
