{{-- Small print under the button, in the muted tone of the brand kit. --}}
@php($brand = \App\Support\BrandKit::get())
<p style="margin:0;font-size:14px;color:{{ \App\Support\BrandKit::mix($brand['text'], $brand['surface'], 0.62) }};">{{ $text }}</p>
