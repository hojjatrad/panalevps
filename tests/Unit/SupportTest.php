<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Support\Fa;
use App\Core\Support\Jalali;
use App\Core\Support\Totp;
use App\Core\Support\Version;
use App\Services\Orders\PaymentService;
use App\Telegram\Support\Sender;
use App\Vpn\Support\LinkBuilder;
use Carbon\CarbonImmutable;
use IntlDateFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class SupportTest extends TestCase
{
    /** @return array<string, array{string, array{int,int,int}}> */
    public static function jalaliDates(): array
    {
        return [
            'نوروز ۱۴۰۳ (سال کبیسه)' => ['2024-03-20', [1403, 1, 1]],
            'آخر سال کبیسه ۱۴۰۳' => ['2025-03-20', [1403, 12, 30]],
            'نوروز ۱۴۰۴' => ['2025-03-21', [1404, 1, 1]],
            'یلدا ۱۴۰۵' => ['2026-12-21', [1405, 9, 30]],
            'انقلاب' => ['1979-02-11', [1357, 11, 22]],
            'مبدأ یونیکس' => ['1970-01-01', [1348, 10, 11]],
        ];
    }

    /** @param array{int,int,int} $jalali */
    #[DataProvider('jalaliDates')]
    public function test_jalali_conversion_matches_known_dates(string $gregorian, array $jalali): void
    {
        [$y, $m, $d] = array_map('intval', explode('-', $gregorian));
        $this->assertSame($jalali, Jalali::fromGregorian($y, $m, $d));
        $this->assertSame([$y, $m, $d], Jalali::toGregorian(...$jalali));
    }

    public function test_jalali_round_trip_for_a_century(): void
    {
        for ($day = CarbonImmutable::create(1970, 1, 1); $day->year < 2071; $day = $day->addDays(17)) {
            $this->assertSame([$day->year, $day->month, $day->day], Jalali::toGregorian(...Jalali::fromGregorian($day->year, $day->month, $day->day)), $day->toDateString());
        }
    }

    public function test_jalali_agrees_with_icu_when_available(): void
    {
        if (! extension_loaded('intl')) {
            $this->markTestSkipped('intl نصب نیست.');
        }
        $icu = new IntlDateFormatter('en_US@calendar=persian', IntlDateFormatter::FULL, IntlDateFormatter::FULL, 'UTC', IntlDateFormatter::TRADITIONAL, 'yyyy-M-d');
        for ($day = CarbonImmutable::create(2000, 1, 1, 12, 0, 0, 'UTC'); $day->year < 2060; $day = $day->addDays(3)) {
            $this->assertSame((string) $icu->format($day), implode('-', Jalali::fromGregorian($day->year, $day->month, $day->day)), $day->toDateString());
        }
    }

    public function test_dates_are_shown_in_tehran_time(): void
    {
        // ساعت ۲۱:۰۰ UTC در تهران فردا است
        $this->assertStringContainsString('1405/10/02', Fa::en(Jalali::format(CarbonImmutable::parse('2026-12-22 21:00:00', 'UTC'), 'Y/m/d')));
    }

    public function test_persian_numbers_and_money(): void
    {
        $this->assertSame('۱۲۳', Fa::digits(123));
        $this->assertSame('123456', Fa::en('۱۲۳٤٥٦'));
        $this->assertSame(1500000, Fa::parseAmount('۱٬۵۰۰٬۰۰۰ تومان'));
        $this->assertNull(Fa::parseAmount('سلام'));
        $this->assertSame('12,500', str_replace('٬', ',', Fa::en(Fa::number(12500))));
    }

    public function test_totp_matches_rfc6238_vectors(): void
    {
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'; // کلید نمونه RFC به Base32
        foreach ([59 => '287082', 1111111109 => '081804', 1234567890 => '005924', 2000000000 => '279037'] as $time => $code) {
            $this->assertSame($code, Totp::code($secret, intdiv($time, 30)));
        }
        $now = intdiv(time(), 30);
        $used = Totp::verify($secret, Totp::code($secret, $now));
        $this->assertNotNull($used);
        $this->assertNull(Totp::verify($secret, Totp::code($secret, $now), 1, $used), 'یک کد نباید دو بار پذیرفته شود');
    }

    public function test_version_constraints(): void
    {
        $this->assertTrue(Version::satisfies('1.2.3', '>=1.0.0'));
        $this->assertTrue(Version::satisfies('1.2.3', '*'));
        $this->assertFalse(Version::satisfies('1.2.3', '>=2.0.0'));
    }

    public function test_vless_reality_link(): void
    {
        $link = LinkBuilder::xray([
            'protocol' => 'vless', 'port' => 443, 'settings' => '{"clients":[],"decryption":"none"}',
            'streamSettings' => json_encode(['network' => 'tcp', 'security' => 'reality', 'realitySettings' => ['serverNames' => ['example.com'], 'shortIds' => ['ab12'], 'settings' => ['publicKey' => 'PUB', 'fingerprint' => 'chrome']]]),
        ], ['id' => 'uuid-1', 'flow' => 'xtls-rprx-vision', 'email' => 'u1'], '1.2.3.4', 'آلمان u1');
        $this->assertNotNull($link);
        $this->assertStringStartsWith('vless://uuid-1@1.2.3.4:443?', $link);
        parse_str((string) parse_url($link, PHP_URL_QUERY), $q);
        $this->assertSame(['reality', 'PUB', 'example.com', 'ab12', 'xtls-rprx-vision', 'tcp', 'none'], [$q['security'], $q['pbk'], $q['sni'], $q['sid'], $q['flow'], $q['type'], $q['encryption']]);
        $this->assertSame('آلمان u1', rawurldecode((string) parse_url($link, PHP_URL_FRAGMENT)));
    }

    public function test_vmess_and_shadowsocks_links(): void
    {
        $vmess = LinkBuilder::xray(['protocol' => 'vmess', 'port' => 80, 'settings' => [], 'streamSettings' => ['network' => 'ws', 'security' => 'none', 'wsSettings' => ['path' => '/ws', 'headers' => ['Host' => 'cdn.test']]]], ['id' => 'x'], 'a.test', 'r');
        $json = json_decode((string) base64_decode(substr((string) $vmess, 8)), true);
        $this->assertSame(['a.test', 80, 'ws', '/ws', 'cdn.test', ''], [$json['add'], $json['port'], $json['net'], $json['path'], $json['host'], $json['tls']]);

        $ss = LinkBuilder::xray(['protocol' => 'shadowsocks', 'port' => 8388, 'settings' => ['method' => '2022-blake3-aes-128-gcm', 'password' => 'SERVER'], 'streamSettings' => []], ['password' => 'USER'], '1.1.1.1', 'r');
        $this->assertSame('2022-blake3-aes-128-gcm:SERVER:USER', base64_decode(strtr(explode('@', substr((string) $ss, 5))[0], '-_', '+/')));
    }

    public function test_transaction_id_is_found_inside_explorer_links(): void
    {
        $hex = str_repeat('ab', 32);
        $base64 = 'q83vASNFZ4mrze8BI0VniavN7wEjRWeJq83vASNFZ4k=';
        foreach ([
            $hex => $hex, '0x'.$hex => '0x'.$hex, 'https://bscscan.com/tx/0x'.$hex => '0x'.$hex, "https://tronscan.org/#/transaction/{$hex}?lang=en" => $hex,
            $base64 => $base64, 'https://tonscan.org/tx/'.rawurlencode($base64) => $base64, 'سلام پول دادم' => '', 'https://bscscan.com/address/0x'.str_repeat('1', 40) => '',
        ] as $text => $expected) {
            $this->assertSame($expected, PaymentService::txidIn((string) $text), (string) $text);
        }
    }

    /** زیرنویس عکس سقف ۱۰۲۴ نویسه دارد؛ برش وسط تگ، کل پیام را در تلگرام خراب می‌کند. */
    public function test_long_text_is_never_cut_inside_html(): void
    {
        $html = '<b>عنوان</b> '.str_repeat('متن <code>کد &amp; نشانه</code> و <a href="https://x.test/?a=1&amp;b=2">لینک</a> ', 60);
        $html .= "\n<blockquote>نقل قول\n".str_repeat("خط دوم\n", 200).'</blockquote>'.str_repeat('بدون‌فاصله', 150);
        $parts = Sender::split($html, 1024);
        $this->assertGreaterThan(3, count($parts));
        foreach ($parts as $part) {
            $this->assertLessThanOrEqual(1024, Sender::length($part));
            foreach (['b', 'code', 'a', 'blockquote'] as $tag) {
                $this->assertSame(preg_match_all("#<{$tag}[ >]#", $part), substr_count($part, "</{$tag}>"), $tag.' باز مانده است');
            }
            $this->assertSame(0, preg_match('/&(?!amp;|lt;|gt;|quot;|#)/', $part), 'نشانه HTML نصفه مانده است');
        }
        $plain = fn (string $text): string => (string) preg_replace('/\s+/u', '', html_entity_decode(strip_tags($text)));
        $this->assertSame($plain($html), $plain(implode('', $parts)), 'هیچ بخشی از متن نباید گم شود');
    }
}
