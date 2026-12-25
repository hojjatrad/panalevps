<?php

declare(strict_types=1);

namespace App\Vpn;

use App\Models\Server;
use InvalidArgumentException;

final class PanelRegistry
{
    /** @var array<string, class-string<Driver>> */
    private array $drivers = [];

    /** @param class-string $class */
    public function register(string $class, string $module): void
    {
        if (! is_subclass_of($class, Driver::class)) {
            throw new InvalidArgumentException("کلاس {$class} در ماژول {$module} از Driver ارث نبرده است.");
        }
        $this->drivers[$class::key()] = $class;
    }

    /** @return array<string, class-string<Driver>> */
    public function all(): array
    {
        return $this->drivers;
    }

    /** @return array<string,string> */
    public function options(): array
    {
        return array_map(fn (string $class): string => $class::label(), $this->drivers);
    }

    public function has(string $key): bool
    {
        return isset($this->drivers[$key]);
    }

    public function for(Server $server): Driver
    {
        $class = $this->drivers[$server->driver] ?? throw new PanelException('driver', "درایور پنل «{$server->driver}» فعال نیست.", 'از بخش ماژول‌ها، ماژول این پنل را فعال کنید.');

        return new $class($server);
    }
}
