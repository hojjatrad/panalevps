@extends('pay.layout')
@section('title', 'انتقال به درگاه بانک')
@section('body')
    <div class="spin" aria-hidden="true"></div>
    <h1>در حال انتقال به درگاه بانک…</h1>
    <p>اگر تا چند ثانیه منتقل نشدید، دکمه زیر را بزنید.</p>
    <form id="bank" method="post" action="{{ $url }}">
        @foreach ($fields as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <button class="btn" type="submit" style="background:#4f46e5">ورود به درگاه</button>
    </form>
    <script nonce="{{ app('csp-nonce') }}">document.getElementById('bank').submit()</script>
@endsection
