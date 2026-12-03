@extends('emails.service')

@section('title', __('Confirm your subscription'))

@section('content')
    @if ($name)
        <p style="margin:0 0 16px 0;">{{ __('Hello :name,', ['name' => $name]) }}</p>
    @endif

    <p style="margin:0;">{{ __('Thank you for subscribing to our newsletter. Click the button below to complete your subscription.') }}</p>

    @include('emails.partials.button', ['url' => $confirmUrl, 'label' => __('Confirm subscription')])
    @include('emails.partials.small', ['text' => __('If you did not request this subscription, you can ignore this email.')])
@endsection
