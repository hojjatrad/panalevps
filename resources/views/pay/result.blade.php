@extends('pay.layout')
@php($title = ['success' => 'پرداخت موفق', 'pending' => 'پرداخت در حال بررسی', 'failed' => 'پرداخت انجام نشد'][$state])
@section('title', $title.' | '.$brand)
@section('body')
    @if ($state === 'success')
        <div class="icon" style="background:#d1fae5"><svg viewBox="0 0 24 24" stroke="#059669"><path d="M5 13l4.5 4.5L19 7.5"/></svg></div>
    @elseif ($state === 'pending')
        <div class="icon" style="background:#fef3c7"><svg viewBox="0 0 24 24" stroke="#d97706"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg></div>
    @else
        <div class="icon" style="background:#ffe4e6"><svg viewBox="0 0 24 24" stroke="#e11d48"><path d="M7 7l10 10M17 7L7 17"/></svg></div>
    @endif
    <h1>{{ $title }}</h1>
    <div class="amount">{{ $amount }}</div>
    @if ($state === 'success')
        <p>مبلغ ثبت شد. به ربات برگردید؛ نتیجه برایتان فرستاده شده است.</p>
        @if ($reference)<p>کد پیگیری</p><span class="ref">{{ $reference }}</span>@endif
    @elseif ($state === 'pending')
        <p>{{ $message ?: 'اگر مبلغ از حساب شما کم شده، نگران نباشید؛ تا چند دقیقه دیگر خودکار بررسی و در ربات اعلام می‌شود.' }}</p>
    @else
        <p>{{ $message ?: 'اگر مبلغی از حساب شما کم شده، بانک حداکثر تا ۷۲ ساعت آن را برمی‌گرداند.' }}</p>
    @endif
    @if ($bot)<a class="btn" style="background:{{ $color }}" href="{{ $bot }}">بازگشت به ربات</a>@endif
@endsection
