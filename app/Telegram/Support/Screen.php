<?php

declare(strict_types=1);

namespace App\Telegram\Support;

use App\Telegram\Api\InputFile;

/** یک صفحه ربات: متن، دکمه‌ها و تصویر اختیاری. Ctx تصمیم می‌گیرد پیام قبلی ویرایش شود یا پیام جدید برود. */
final class Screen
{
    /** شکل مجاز رسانه: فایل آپلودشده بدون «..»، شناسه فایل تلگرام یا آدرس https. */
    public const MEDIA = '#^(uploads/(?!.*\.\.)[A-Za-z0-9/_.-]+|[A-Za-z0-9_-]{10,}|https://[^\s]+)$#';

    /** @var list<list<array<string,mixed>>> */
    private array $rows = [];

    /** @var array<string,mixed>|null */
    private ?array $markup = null;

    public string|InputFile|null $photo = null;

    /** photo، video، document، animation یا voice */
    public string $mediaType = 'photo';

    private function __construct(public string $text) {}

    public static function make(string $text): self
    {
        return new self($text);
    }

    /** @param array<string,mixed>|null ...$buttons */
    public function row(?array ...$buttons): self
    {
        $buttons = array_values(array_filter($buttons));
        if ($buttons !== []) {
            $this->rows[] = $buttons;
        }

        return $this;
    }

    /** @param iterable<array<string,mixed>|null> $buttons */
    public function grid(iterable $buttons, int $perRow = 2): self
    {
        $list = [];
        foreach ($buttons as $button) {
            if ($button !== null) {
                $list[] = $button;
            }
        }
        foreach (array_chunk($list, max(1, $perRow)) as $chunk) {
            $this->rows[] = $chunk;
        }

        return $this;
    }

    public function photo(string|InputFile|null $photo): self
    {
        return $this->media('photo', $photo);
    }

    /** فایل آپلودشده در پنل با مسیر uploads/ ذخیره می‌شود و فایل تلگرام با file_id. */
    public function media(string $type, string|InputFile|null $file): self
    {
        $this->mediaType = in_array($type, ['photo', 'video', 'document', 'animation', 'voice'], true) ? $type : 'document';
        if (is_string($file) && preg_match(self::MEDIA, $file) !== 1) {
            $file = null;
        }
        $this->photo = is_string($file) && str_starts_with($file, 'uploads/') ? InputFile::path(storage_path('app/public/'.$file)) : $file;

        return $this;
    }

    public function back(string $data = 'menu', bool $home = true): self
    {
        $buttons = [Btn::cb(bt('common.back'), $data)];
        if ($home && $data !== 'menu') {
            $buttons[] = Btn::cb(bt('common.home'), 'menu');
        }
        $this->rows[] = $buttons;

        return $this;
    }

    /** @param array<string,mixed> $markup */
    public function markup(array $markup): self
    {
        $this->markup = $markup;

        return $this;
    }

    /** @return array<string,mixed>|null */
    public function keyboard(): ?array
    {
        return $this->markup ?? ($this->rows === [] ? null : ['inline_keyboard' => $this->rows]);
    }

    public function isReplyKeyboard(): bool
    {
        return isset($this->markup['keyboard']) || isset($this->markup['remove_keyboard']);
    }
}
