@extends('emails.service')

@section('title', __('Your preferences'))

@section('content')
    @if ($name)
        <p style="margin:0 0 16px 0;">{{ __('Hello :name,', ['name' => $name]) }}</p>
    @endif

    <p style="margin:0;">{{ __('Use the button below to choose what you receive from :organisation.', ['organisation' => \App\Support\Organisation::name()]) }}</p>

    @include('emails.partials.button', ['url' => $url, 'label' => __('Open my preferences')])
    @include('emails.partials.small', ['text' => __('If you did not ask for this link, you can ignore this email.')])
@endsection
