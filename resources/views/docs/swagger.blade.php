<!doctype html>
<html lang="fa">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Swagger | {{ $title }}</title>
    <link rel="icon" href="/icon.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/swagger/swagger-ui.css">
    <style>@font-face { font-family: Vazirmatn; src: url('/fonts/Vazirmatn-Variable.woff2') format('woff2'); font-weight: 100 900 } body { margin: 0; background: #fff } .swagger-ui, .swagger-ui .info .title, .swagger-ui .opblock-tag, .swagger-ui .opblock .opblock-summary-description { font-family: Vazirmatn, sans-serif } .swagger-ui .renderedMarkdown, .swagger-ui .opblock-summary-description { direction: rtl; text-align: right } .swagger-ui .topbar { display: none } .back { display: block; padding: 12px 20px; font-family: Vazirmatn, sans-serif; direction: rtl }</style>
</head>
<body>
<a class="back" href="{{ route('docs', $name) }}">بازگشت به مستندات فارسی</a>
<div id="ui"></div>
<script nonce="{{ app('csp-nonce') }}" src="/assets/swagger/swagger-ui-bundle.js"></script>
<script nonce="{{ app('csp-nonce') }}">SwaggerUIBundle({ url: @json(route('docs.json', $name, false)), dom_id: '#ui', deepLinking: true, docExpansion: 'none', defaultModelsExpandDepth: -1, filter: true })</script>
</body>
</html>
