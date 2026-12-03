{{--
    The frame of the emails the public pages send (confirm your subscription, the link to the
    preferences). It wears the brand kit, like the pages those emails lead to.
--}}
@php
    use App\Support\BrandKit;
    use App\Support\Organisation;

    $brand = BrandKit::get();
    $font = BrandKit::fontStack($brand);
    $onBackground = BrandKit::mix(BrandKit::inkOn($brand['background']), $brand['background'], 0.62);
    $organisation = Organisation::name();
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title')</title>
</head>
<body style="margin:0;padding:0;background-color:{{ $brand['background'] }};">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="{{ $brand['background'] }}" style="background-color:{{ $brand['background'] }};">
<tr><td align="center" style="padding:32px 12px;">
    <table role="presentation" width="520" cellpadding="0" cellspacing="0" border="0" style="width:520px;max-width:100%;">
        <tr><td align="center" style="padding:0 0 20px 0;">
            @if ($brand['logo_url'] !== '')
                <img src="{{ $brand['logo_url'] }}" alt="{{ $organisation }}" height="40" style="display:inline-block;height:40px;width:auto;max-width:240px;border:0;">
            @else
                <span style="font-family:{!! $font !!};font-size:18px;font-weight:700;color:{{ BrandKit::inkOn($brand['background']) }};">{{ $organisation }}</span>
            @endif
        </td></tr>
        <tr><td align="center" bgcolor="{{ $brand['surface'] }}" style="background-color:{{ $brand['surface'] }};border-radius:{{ $brand['radius'] * 2 }}px;padding:36px 32px;font-family:{!! $font !!};font-size:16px;line-height:1.6;color:{{ $brand['text'] }};">
            <h1 style="margin:0 0 16px 0;font-size:22px;line-height:1.3;color:{{ $brand['text'] }};">@yield('title')</h1>
            @yield('content')
        </td></tr>
        <tr><td align="center" style="padding:20px 16px 0 16px;font-family:{!! $font !!};font-size:12px;line-height:1.6;color:{{ $onBackground }};">
            {{ $organisation }}@if (Organisation::address() !== '') · {{ Organisation::address() }}@endif
        </td></tr>
    </table>
</td></tr>
</table>
</body>
</html>
