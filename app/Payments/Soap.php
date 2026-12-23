<?php

declare(strict_types=1);

namespace App\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** کلاینت کوچک SOAP برای وب‌سرویس بانک‌ها؛ به افزونه soap که روی بیشتر هاست‌ها خاموش است نیاز ندارد. */
final class Soap
{
    /**
     * @param  array<string,mixed>  $params
     * @return string بدنه خام پاسخ
     */
    public static function call(string $endpoint, string $method, array $params, string $namespace): string
    {
        [$ns, $action, $qualified] = self::describe($endpoint, $method, $namespace);
        $prefix = $qualified ? 'ns:' : '';
        $body = '<?xml version="1.0" encoding="UTF-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/" xmlns:ns="'.e($ns).'"><soap:Body><ns:'.$method.'>'.self::xml($params, $prefix).'</ns:'.$method.'></soap:Body></soap:Envelope>';
        try {
            $response = Http::connectTimeout(8)->timeout(25)->withHeaders(['SOAPAction' => '"'.$action.'"'])->withBody($body, 'text/xml; charset=utf-8')->post($endpoint);
        } catch (ConnectionException $e) {
            throw new GatewayException('ارتباط با بانک برقرار نشد. چند دقیقه دیگر دوباره تلاش کنید.', $e->getMessage());
        }
        if (! $response->successful()) {
            throw new GatewayException('بانک پاسخ معتبری نداد.', 'HTTP '.$response->status().' '.mb_substr(strip_tags($response->body()), 0, 300));
        }

        return $response->body();
    }

    public static function value(string $xml, string $tag): ?string
    {
        return preg_match('#<(?:[\w-]+:)?'.preg_quote($tag, '#').'(?:\s[^>]*)?>(.*?)</(?:[\w-]+:)?'.preg_quote($tag, '#').'>#s', $xml, $m) === 1 ? html_entity_decode(trim($m[1]), ENT_XML1) : null;
    }

    /**
     * namespace و SOAPAction از WSDL خود بانک خوانده می‌شود تا با تغییر نسخه وب‌سرویس خراب نشود.
     *
     * @return array{0:string,1:string,2:bool}
     */
    private static function describe(string $endpoint, string $method, string $fallback): array
    {
        $key = 'wsdl:'.sha1($endpoint.$method);
        /** @var array{0:string,1:string,2:bool}|null $known */
        $known = Cache::get($key);
        if ($known !== null) {
            return $known;
        }
        try {
            $response = Http::connectTimeout(6)->timeout(15)->get($endpoint.'?wsdl');
            $wsdl = $response->successful() ? $response->body() : '';
        } catch (ConnectionException) {
            $wsdl = '';
        }
        $dotnet = str_contains($fallback, 'NewIPGServices');
        $ns = preg_match('/targetNamespace="([^"]+)"/', $wsdl, $m) === 1 ? $m[1] : $fallback;
        $action = preg_match('/operation[^>]+name="'.preg_quote($method, '/').'"[^>]*>\s*<[^>]+soapAction="([^"]*)"/s', $wsdl, $m) === 1 ? $m[1] : ($dotnet ? rtrim($fallback, '/').'/'.$method : '');
        $found = [$ns, $action, $wsdl !== '' ? str_contains($wsdl, 'elementFormDefault="qualified"') : $dotnet];
        if ($wsdl !== '') {
            Cache::put($key, $found, 86400); // نتیجه ناموفق ذخیره نمی‌شود تا دفعه بعد دوباره امتحان شود
        }

        return $found;
    }

    /** @param array<string,mixed> $params */
    private static function xml(array $params, string $prefix): string
    {
        $out = '';
        foreach ($params as $name => $value) {
            $out .= "<{$prefix}{$name}>".(is_array($value) ? self::xml($value, $prefix) : htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES)).'</'.$prefix.$name.'>';
        }

        return $out;
    }
}
