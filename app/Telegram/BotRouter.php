<?php

declare(strict_types=1);

namespace App\Telegram;

/** ثبت مسیرهای ربات. داده دکمه به شکل «فعل:پارامتر۱:پارامتر۲» است (سقف تلگرام ۶۴ بایت). */
final class BotRouter
{
    /** @var array<string, array{0:class-string,1:string}> */
    private array $callbacks = [];

    /** @var array<string, array{0:class-string,1:string}> */
    private array $states = [];

    /** @var array<string, array{0:class-string,1:string}> */
    private array $commands = [];

    /** @var array<string, array{label:string,emoji:string,callback:string}> بخش‌هایی که در منوساز قابل انتخاب‌اند */
    private array $actions = [];

    /**
     * @param  class-string  $handler
     * @param  array<string,string>  $map
     */
    public function callbacks(string $handler, array $map): self
    {
        foreach ($map as $verb => $method) {
            $this->callbacks[$verb] = [$handler, $method];
        }

        return $this;
    }

    /**
     * @param  class-string  $handler
     * @param  array<string,string>  $map
     */
    public function states(string $handler, array $map): self
    {
        foreach ($map as $state => $method) {
            $this->states[$state] = [$handler, $method];
        }

        return $this;
    }

    /** @param class-string $handler */
    public function command(string $name, string $handler, string $method): self
    {
        $this->commands[$name] = [$handler, $method];

        return $this;
    }

    public function action(string $key, string $label, string $emoji, string $callback): self
    {
        $this->actions[$key] = compact('label', 'emoji', 'callback');

        return $this;
    }

    /** @return list<string> */
    public function verbs(): array
    {
        return array_map(strval(...), array_keys($this->callbacks));
    }

    /** @return array{0:class-string,1:string}|null */
    public function findCallback(string $verb): ?array
    {
        return $this->callbacks[$verb] ?? null;
    }

    /** @return array{0:class-string,1:string}|null */
    public function findState(string $state): ?array
    {
        return $this->states[$state] ?? null;
    }

    /** @return array{0:class-string,1:string}|null */
    public function findCommand(string $command): ?array
    {
        return $this->commands[$command] ?? null;
    }

    /** @return array<string, array{label:string,emoji:string,callback:string}> */
    public function actions(): array
    {
        return $this->actions;
    }
}
