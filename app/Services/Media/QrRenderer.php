<?php

declare(strict_types=1);

namespace App\Services\Media;

use App\Core\Support\Fa;
use App\Core\Support\PersianShaper;
use App\Models\Service;
use App\Telegram\Api\InputFile;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Data\QRMatrix;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use GdImage;
use RuntimeException;
use Throwable;

/** ساخت کیوآر ساده و کارت تصویری برندشده. بدون GD هم کیوآر ساده ساخته می‌شود. */
final class QrRenderer
{
    public function plain(string $data): ?InputFile
    {
        $png = $this->png($data);

        return $png !== null ? InputFile::contents($png, 'qr.png') : null;
    }

    public function branded(string $data, Service $service): ?InputFile
    {
        if (! function_exists('imagettftext')) {
            return $this->plain($data);
        }
        try {
            return InputFile::contents($this->card($data, $service), 'service.png');
        } catch (Throwable $e) {
            report($e); // نقص فونت یا حافظه نباید تحویل سرویس را متوقف کند

            return $this->plain($data);
        }
    }

    /** PNG خاکستری مستقیم با zlib ساخته می‌شود تا به GD وابسته نباشد. */
    public function png(string $data, int $scale = 10, int $margin = 4): ?string
    {
        $matrix = $this->matrix($data);
        if ($matrix === null) {
            return null;
        }
        $size = $matrix->getSize();
        $width = ($size + 2 * $margin) * $scale;
        $rows = '';
        for ($y = -$margin; $y < $size + $margin; $y++) {
            $row = "\0"; // فیلتر سطر
            for ($x = -$margin; $x < $size + $margin; $x++) {
                $dark = $x >= 0 && $y >= 0 && $x < $size && $y < $size && $matrix->check($x, $y);
                $row .= str_repeat($dark ? "\x00" : "\xff", $scale);
            }
            $rows .= str_repeat($row, $scale);
        }
        $chunk = fn (string $type, string $body): string => pack('N', strlen($body)).$type.$body.pack('N', crc32($type.$body));

        return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, $width, 8, 0, 0, 0, 0)).$chunk('IDAT', (string) gzcompress($rows, 9)).$chunk('IEND', '');
    }

    private function matrix(string $data): ?QRMatrix
    {
        foreach ([EccLevel::M, EccLevel::L] as $level) {
            try {
                return (new QRCode(new QROptions(['eccLevel' => $level, 'addQuietzone' => false])))->addByteSegment($data)->getQRMatrix();
            } catch (Throwable) {
                continue; // داده برای این سطح خطا زیاد است
            }
        }

        return null; // کانفیگ خیلی بلند در کیوآر جا نمی‌شود
    }

    private function card(string $data, Service $service): string
    {
        $matrix = $this->matrix($data) ?? throw new RuntimeException('QR data too long');
        [$w, $h] = [900, 1180];
        $image = imagecreatetruecolor($w, $h);
        imagealphablending($image, true);
        imageantialias($image, true);
        [$r, $g, $b] = $this->rgb((string) ($service->bot->color ?? '#6366f1'));
        for ($y = 0; $y < $h; $y++) {
            $shade = fn (int $value): int => max(0, min(255, (int) ($value * (1 - $y / $h * 0.45))));
            imageline($image, 0, $y, $w, $y, (int) imagecolorallocate($image, $shade($r), $shade($g), $shade($b)));
        }
        $white = (int) imagecolorallocate($image, 255, 255, 255);
        $soft = (int) imagecolorallocatealpha($image, 255, 255, 255, 40);
        $ink = (int) imagecolorallocate($image, 24, 24, 40);
        $gray = (int) imagecolorallocate($image, 110, 116, 135);
        $bold = resource_path('fonts/Vazirmatn-Bold.ttf');
        $medium = resource_path('fonts/Vazirmatn-Medium.ttf');

        $this->text($image, $bold, 40, $w / 2, 104, $white, (string) setting('general.brand', '', $service->bot_id));
        $this->text($image, $medium, 24, $w / 2, 158, $soft, $service->name);
        $this->rounded($image, 90, 205, 810, 925, 44, $white);

        $size = $matrix->getSize();
        $cell = intdiv(620, $size);
        $left = intdiv($w - $cell * $size, 2);
        $top = 205 + intdiv(720 - $cell * $size, 2);
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($matrix->check($x, $y)) {
                    imagefilledrectangle($image, $left + $x * $cell, $top + $y * $cell, $left + ($x + 1) * $cell - 1, $top + ($y + 1) * $cell - 1, $ink);
                }
            }
        }
        $facts = [['حجم', Fa::volume($service->volume_bytes)], ['زمان', Fa::days($service->days)], ['لوکیشن', (string) ($service->server?->location->name ?? 'همه')]];
        foreach ($facts as $i => [$label, $value]) {
            // چیدمان راست‌به‌چپ: اولین مورد سمت راست
            $center = $w - 210 - $i * 240;
            $this->rounded($image, (int) $center - 108, 965, (int) $center + 108, 1095, 28, $white);
            $this->text($image, $medium, 18, $center, 1008, $gray, $label);
            $this->text($image, $bold, 23, $center, 1060, $ink, $value, 196);
        }
        $this->text($image, $medium, 17, $w / 2, 1145, $soft, '@'.$service->bot->username);
        ob_start();
        imagepng($image, null, 7);

        return (string) ob_get_clean();
    }

    private function text(GdImage $image, string $font, int $size, float $center, int $baseline, int $color, string $text, int $maxWidth = 780): void
    {
        // ایموجی در فونت فارسی گلیف ندارد و به شکل مربع خالی درمی‌آید
        $text = trim((string) preg_replace('/[\x{1F000}-\x{1FFFF}\x{2600}-\x{27BF}\x{FE0F}\x{200D}]/u', '', $text));
        if ($text === '') {
            return;
        }
        $shaped = PersianShaper::shape($text);
        do {
            $box = (array) imagettfbbox($size, 0, $font, $shaped);
            $width = $box[2] - $box[0];
        } while ($width > $maxWidth && --$size > 9);
        imagettftext($image, $size, 0, (int) ($center - $width / 2 - $box[0]), $baseline, $color, $font, $shaped);
    }

    private function rounded(GdImage $image, int $x1, int $y1, int $x2, int $y2, int $radius, int $color): void
    {
        imagefilledrectangle($image, $x1 + $radius, $y1, $x2 - $radius, $y2, $color);
        imagefilledrectangle($image, $x1, $y1 + $radius, $x2, $y2 - $radius, $color);
        foreach ([[$x1 + $radius, $y1 + $radius], [$x2 - $radius, $y1 + $radius], [$x1 + $radius, $y2 - $radius], [$x2 - $radius, $y2 - $radius]] as [$cx, $cy]) {
            imagefilledellipse($image, $cx, $cy, $radius * 2, $radius * 2, $color);
        }
    }

    /** @return array{0:int,1:int,2:int} */
    private function rgb(string $hex): array
    {
        return preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/i', $hex, $m) === 1 ? [(int) hexdec($m[1]), (int) hexdec($m[2]), (int) hexdec($m[3])] : [99, 102, 241];
    }
}
