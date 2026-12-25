@php($methods = ['get' => 'c-blue', 'post' => 'c-emerald', 'put' => 'c-amber', 'patch' => 'c-amber', 'delete' => 'c-rose'])
<!doctype html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>مستندات {{ $title }} | {{ setting('general.brand', 'پنل فروش') }}</title>
    <link rel="icon" href="/icon.svg" type="image/svg+xml">
    <link rel="preload" href="/fonts/Vazirmatn-Variable.woff2" as="font" type="font/woff2" crossorigin>
    <script nonce="{{ app('csp-nonce') }}">
        (function () {
            var theme = localStorage.getItem('theme') || 'auto';
            if (theme === 'dark' || (theme === 'auto' && matchMedia('(prefers-color-scheme: dark)').matches)) document.documentElement.classList.add('dark');
            document.documentElement.style.setProperty('--primary', @json(setting('appearance.primary', '#6366f1')));
        })()
    </script>
    @vite(['resources/css/app.css'], 'assets')
</head>
<body class="docs">
<header class="sticky top-0 z-20 border-b bg-surface/90 backdrop-blur">
    <div class="mx-auto flex max-w-7xl flex-wrap items-center gap-3 px-4 py-3">
        <a href="{{ route('docs', $name) }}" class="me-auto"><b class="text-[17px]">{{ $title }}</b><span class="ms-2 hidden text-soft sm:inline">{{ $subtitle }}</span></a>
        <label class="input flex !w-56 items-center !py-0 max-sm:order-last max-sm:!w-full"><input id="find" type="search" placeholder="جستجو در مسیرها" class="h-10 w-full bg-transparent outline-none" aria-label="جستجو"></label>
        @foreach ($others as $key => $other)<a class="btn btn-ghost" href="{{ route('docs', $key) }}">{{ $other[0] }}</a>@endforeach
        <a class="btn btn-plain" href="{{ route('docs.swagger', $name) }}">Swagger</a>
        <a class="btn btn-plain max-sm:hidden" href="{{ route('docs.json', $name) }}">OpenAPI</a>
    </div>
</header>
<div class="mx-auto grid max-w-7xl gap-6 px-4 py-6 lg:grid-cols-[230px_minmax(0,1fr)]">
    <nav class="hidden lg:block" aria-label="بخش‌ها">
        <div class="sticky top-20 grid max-h-[calc(100dvh-6rem)] gap-0.5 overflow-y-auto pb-6 text-[13.5px]">
            <a class="rounded-lg px-3 py-1.5 font-bold hover:bg-raised" href="#start">شروع</a>
            @foreach ($sections as $section)<a class="rounded-lg px-3 py-1.5 text-soft hover:bg-raised hover:text-ink" href="#{{ $section['id'] }}">{{ $section['name'] }}</a>@endforeach
            @if ($webhooks)<a class="rounded-lg px-3 py-1.5 text-soft hover:bg-raised hover:text-ink" href="#webhooks">وب‌هوک‌ها</a>@endif
        </div>
    </nav>
    <main class="min-w-0">
        <section id="start" class="card docs-text mb-8 scroll-mt-24 p-5 sm:p-7">
            <h1 class="mb-3 text-[22px] font-extrabold">{{ $subtitle }}</h1>
            <p class="mb-4">آدرس پایه: <code dir="ltr">{{ $server }}</code></p>
            {!! $intro !!}
        </section>
        @foreach ($sections as $section)
            <section id="{{ $section['id'] }}" class="mb-9 scroll-mt-24" data-section>
                <h2 class="text-[18px] font-extrabold">{{ $section['name'] }}</h2>
                @if ($section['description'])<p class="mb-3 text-soft">{{ $section['description'] }}</p>@endif
                <div class="card mt-3 divide-y overflow-hidden">
                    @foreach ($section['operations'] as $op)
                        <details id="{{ $op['id'] }}" class="scroll-mt-24" data-op="{{ $op['method'].' '.$op['path'].' '.$op['summary'] }}">
                            <summary class="flex list-none flex-wrap items-center gap-x-3 gap-y-1 px-4 py-3 hover:bg-raised/60">
                                <span class="badge {{ $methods[$op['method']] }} w-16 justify-center !font-bold" dir="ltr">{{ strtoupper($op['method']) }}</span>
                                <code class="!bg-transparent !p-0 font-semibold" dir="ltr">{{ $op['path'] }}</code>
                                <span class="ms-auto text-soft">{{ $op['summary'] }}</span>
                                @if ($op['public'])<span class="badge c-slate">بدون توکن</span>@endif
                            </summary>
                            <div class="grid gap-5 border-t bg-raised/30 p-4 xl:grid-cols-2">
                                <div class="docs-text min-w-0">
                                    {!! $op['html'] !!}
                                    @if ($op['params'])
                                        <h3>پارامترها</h3>
                                        <table><tbody>@foreach ($op['params'] as $p)<tr><td><code dir="ltr">{{ $p['name'] }}</code>@if ($p['required'])<i>لازم</i>@endif</td><td><small dir="ltr">{{ $p['type'] }}</small></td><td>{{ $p['text'] }} <small>{{ $p['in'] }}</small></td></tr>@endforeach</tbody></table>
                                    @endif
                                    @if ($op['body'])<h3>بدنه درخواست</h3>@include('docs.rows', ['rows' => $op['body']])@endif
                                    @if ($op['returns'])<details class="docs-more"><summary>فیلدهای پاسخ {{ $op['status'] }}</summary>@include('docs.rows', ['rows' => $op['returns'], 'plain' => true])</details>@endif
                                    <h3>خطاها</h3>
                                    <table><tbody>@foreach ($op['errors'] as $e)<tr><td><code dir="ltr">{{ $e['status'] }}</code></td><td>{{ $e['text'] }}</td></tr>@endforeach</tbody></table>
                                </div>
                                <div class="grid min-w-0 content-start gap-3">
                                    <div class="docs-code"><span>درخواست</span><button type="button" data-copy>کپی</button><pre dir="ltr">{{ $op['curl'] }}</pre></div>
                                    <div class="docs-code"><span>پاسخ {{ $op['status'] }}</span><button type="button" data-copy>کپی</button><pre dir="ltr">{{ $op['example'] }}</pre></div>
                                </div>
                            </div>
                        </details>
                    @endforeach
                </div>
            </section>
        @endforeach
        @if ($webhooks)
            <section id="webhooks" class="mb-9 scroll-mt-24" data-section>
                <h2 class="text-[18px] font-extrabold">وب‌هوک‌ها</h2>
                <div class="card docs-text mt-3 p-5">
                    <p>در پنل، بخش «وب‌هوک‌های خروجی» آدرس خود را ثبت کنید. هر رویداد با روش <code dir="ltr">POST</code> فرستاده می‌شود و باید در ۱۲ ثانیه پاسخ ۲xx بگیرد؛ وگرنه پس از ۳۰ ثانیه، ۵ دقیقه، ۳۰ دقیقه و ۲ ساعت دوباره تلاش می‌شود. مقدار <code dir="ltr">id</code> برای هر رویداد ثابت است، پس پیام تکراری را با آن بشناسید.</p>
                    <p>پیش از پردازش، امضا را بررسی کنید:</p>
                    <div class="docs-code"><span>PHP</span><button type="button" data-copy>کپی</button><pre dir="ltr">$body = file_get_contents('php://input');
$time = $_SERVER['HTTP_X_WEBHOOK_TIMESTAMP'];
$sign = hash_hmac('sha256', $time.'.'.$body, YOUR_SECRET);
if (abs(time() - (int) $time) &gt; 300 || ! hash_equals($sign, $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'])) {
    http_response_code(401);
    exit;
}
$event = json_decode($body, true);</pre></div>
                </div>
                <div class="card mt-3 divide-y overflow-hidden">
                    @foreach ($webhooks as $hook)
                        <details data-op="{{ $hook['name'].' '.$hook['summary'] }}"><summary class="flex list-none items-center gap-3 px-4 py-3 hover:bg-raised/60"><code class="!bg-transparent !p-0 font-semibold" dir="ltr">{{ $hook['name'] }}</code><span class="ms-auto text-soft">{{ $hook['summary'] }}</span></summary>
                            <div class="grid gap-5 border-t bg-raised/30 p-4 xl:grid-cols-2"><div class="docs-text min-w-0">@include('docs.rows', ['rows' => $hook['rows'], 'plain' => true])</div><div class="docs-code content-start"><span>نمونه</span><button type="button" data-copy>کپی</button><pre dir="ltr">{{ $hook['example'] }}</pre></div></div></details>
                    @endforeach
                </div>
            </section>
        @endif
        <p id="none" class="hidden py-16 text-center text-soft">چیزی با این جستجو پیدا نشد.</p>
    </main>
</div>
<script nonce="{{ app('csp-nonce') }}">
    document.addEventListener('click', function (e) {
        var button = e.target.closest('[data-copy]');
        if (!button) return;
        var text = button.parentNode.querySelector('pre').textContent;
        (navigator.clipboard ? navigator.clipboard.writeText(text) : Promise.reject()).then(function () { button.textContent = 'کپی شد'; }, function () {
            var range = document.createRange(); range.selectNodeContents(button.parentNode.querySelector('pre')); var s = getSelection(); s.removeAllRanges(); s.addRange(range); button.textContent = 'انتخاب شد';
        });
        setTimeout(function () { button.textContent = 'کپی'; }, 1500);
    });
    document.getElementById('find').addEventListener('input', function (e) {
        var words = e.target.value.trim().toLowerCase().split(/\s+/), any = false;
        document.querySelectorAll('[data-section]').forEach(function (section) {
            var name = section.querySelector('h2').textContent, shown = 0;
            section.querySelectorAll('[data-op]').forEach(function (op) {
                var ok = words.every(function (w) { return (op.dataset.op + ' ' + name).toLowerCase().indexOf(w) >= 0; });
                op.hidden = !ok; shown += ok ? 1 : 0;
            });
            section.hidden = !shown; any = any || shown > 0;
        });
        document.getElementById('none').classList.toggle('hidden', any);
    });
    function reveal() { var el = location.hash && document.getElementById(location.hash.slice(1)); if (el && el.tagName === 'DETAILS') el.open = true; }
    addEventListener('hashchange', reveal); reveal();
</script>
</body>
</html>
