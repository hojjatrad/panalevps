<?php

declare(strict_types=1);

namespace App\Telegram\Api;

final class InputFile
{
    private function __construct(public readonly string $contents, public readonly string $name, public readonly ?string $path) {}

    public static function contents(string $contents, string $name): self
    {
        return new self($contents, $name, null);
    }

    public static function path(string $path, ?string $name = null): self
    {
        return new self('', $name ?? basename($path), $path);
    }

    /** @return resource|string */
    public function body(): mixed
    {
        if ($this->path !== null) {
            $handle = fopen($this->path, 'rb');

            return $handle !== false ? $handle : '';
        }

        return $this->contents;
    }
}
