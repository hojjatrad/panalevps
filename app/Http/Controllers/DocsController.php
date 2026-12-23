<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\OpenApi\ClientSpec;
use App\Http\OpenApi\Reader;
use App\Http\OpenApi\RestSpec;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/** مستندات API: صفحه فارسی، فایل OpenAPI و Swagger UI. */
final class DocsController
{
    private const DOCS = ['api' => ['REST API', 'فروش از سایت و مدیریت پنل', RestSpec::class], 'client' => ['Client API', 'نرم‌افزار اختصاصی و مینی‌اپ', ClientSpec::class]];

    public function show(string $name): View
    {
        $document = $this->document($name);
        $reader = new Reader($document);

        return view('docs.page', ['name' => $name, 'title' => self::DOCS[$name][0], 'subtitle' => self::DOCS[$name][1], 'others' => array_diff_key(self::DOCS, [$name => 1]), 'intro' => Str::markdown($document['info']['description'], ['html_input' => 'strip']), 'server' => $document['servers'][0]['url'], 'sections' => $reader->sections(), 'webhooks' => $reader->webhooks()]);
    }

    public function json(string $name): JsonResponse
    {
        return response()->json($this->document($name), options: JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function swagger(string $name): View
    {
        $this->document($name);

        return view('docs.swagger', ['name' => $name, 'title' => self::DOCS[$name][0]]);
    }

    /** @return array<string,mixed> */
    private function document(string $name): array
    {
        abort_unless(isset(self::DOCS[$name]) && (setting('api.docs', true) || Auth::guard('admin')->check()), 404);

        return self::DOCS[$name][2]::document();
    }
}
