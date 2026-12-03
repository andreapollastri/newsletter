{{-- A button in the primary colour of the brand kit; its text turns black or white by itself. --}}
@php($brand = \App\Support\BrandKit::get())
<p style="margin:28px 0;">
    <a href="{{ $url }}" style="display:inline-block;background-color:{{ $brand['accent'] }};color:{{ \App\Support\BrandKit::inkOn($brand['accent']) }};text-decoration:none;padding:14px 32px;border-radius:{{ $brand['radius'] }}px;font-weight:600;font-size:16px;">{{ $label }}</a>
</p>
