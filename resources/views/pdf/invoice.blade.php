@php use App\Core\Support\Fa; @endphp
<style>
    body { font-family: vazirmatn; color: #1f2333; font-size: 10pt; line-height: 1.7 }
    .head { background: {{ $color }}; color: #ffffff; padding: 9mm 14mm }
    .head td { vertical-align: middle; color: #ffffff }
    .brand { font-size: 17pt; font-weight: bold }
    .muted { color: #6b7185 }
    .box { padding: 7mm 14mm 0 14mm }
    .label { color: #6b7185; font-size: 8.5pt }
    table.items { width: 100%; border-collapse: collapse; margin-top: 2mm }
    table.items th { background: #f3f4f9; color: #4b5168; font-weight: bold; padding: 3mm; text-align: right; border-bottom: 0.3mm solid #dfe2ec }
    table.items td { padding: 3mm; border-bottom: 0.2mm solid #eceef5 }
    .amount { text-align: left; white-space: nowrap }
    .total td { font-size: 13pt; font-weight: bold; color: {{ $color }}; border-bottom: none }
    .stamp { border: 0.5mm solid {{ $refunded ? '#8b5cf6' : '#059669' }}; color: {{ $refunded ? '#7c3aed' : '#059669' }}; padding: 2mm 4mm; font-weight: bold; text-align: center; font-size: 11pt }
</style>

<div class="head">
    <table width="100%" dir="rtl"><tr>
        @if ($logo)<td width="20mm"><img src="{{ $logo }}" style="height: 15mm; max-width: 18mm"></td>@endif
        <td><div class="brand">{{ $brand }}</div>@if ($bot)<div><bdo dir="ltr">{{ '@'.$bot }}</bdo></div>@endif</td>
        <td style="text-align: left"><div style="font-size: 13pt; font-weight: bold">فاکتور فروش</div><div>شماره <bdo dir="ltr">{{ $code }}</bdo></div><div>{{ Fa::digits($date) }}</div></td>
    </tr></table>
</div>

<div class="box">
    <table width="100%" dir="rtl"><tr>
        <td width="48%" style="vertical-align: top">
            <div class="label">خریدار</div>
            <div><b>{{ $customer }}</b></div>
            @if ($phone)<div>تلفن: {{ $phone }}</div>@endif
            @if ($customer_id)<div>شناسه مشتری: {{ $customer_id }}</div>@endif
        </td>
        <td width="52%" style="vertical-align: top">
            <div class="label">فروشنده</div>
            <div><b>{{ $brand }}</b></div>
            @if ($seller){!! nl2br(e(Fa::digits($seller))) !!}@endif
            @if ($support)<div>پشتیبانی: <bdo dir="ltr">{{ $support }}</bdo></div>@endif
        </td>
    </tr></table>
</div>

<div class="box">
    <div><b>{{ $title }}</b>@if ($service) <span class="muted">({{ $service }})</span>@endif</div>
    <table class="items" dir="rtl">
        <thead><tr><th width="70%">شرح</th><th width="30%" class="amount" style="text-align: left">مبلغ (تومان)</th></tr></thead>
        <tbody>
        @forelse ($lines as $line)
            <tr><td>{{ Fa::digits($line['label']) }}</td><td class="amount">{{ $line['amount'] < 0 ? Fa::number(abs($line['amount'])).' −' : Fa::number($line['amount']) }}</td></tr>
        @empty
            <tr><td>{{ $title }}</td><td class="amount">{{ Fa::number($subtotal) }}</td></tr>
        @endforelse
            <tr class="total"><td>مبلغ نهایی</td><td class="amount">{{ Fa::number($total) }}</td></tr>
        </tbody>
    </table>
</div>

<div class="box">
    <div class="label">پرداخت</div>
    <table class="items" dir="rtl">
        @foreach ($payments as $payment)
            <tr><td>{{ $payment['title'] }}</td><td>{{ $payment['date'] }}</td><td>@if ($payment['reference'])پیگیری <bdo dir="ltr">{{ $payment['reference'] }}</bdo>@endif</td><td class="amount">{{ Fa::number($payment['amount']) }}</td></tr>
        @endforeach
        @if ($wallet > 0)
            <tr><td>کیف پول</td><td>{{ $date }}</td><td></td><td class="amount">{{ Fa::number($wallet) }}</td></tr>
        @endif
        @if ($total === 0)
            <tr><td colspan="4">رایگان</td></tr>
        @endif
    </table>
</div>

<div class="box">
    <table width="100%" dir="rtl"><tr><td width="70%" class="muted">{!! nl2br(e(Fa::digits($note !== '' ? $note : 'از خرید شما سپاسگزاریم.'))) !!}</td><td width="30%" class="stamp">{{ $status }}</td></tr></table>
</div>
