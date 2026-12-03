@extends('subscribe.layout')

@section('title', __('Check your email'))
@section('icon', 'mail')

@section('content')
    <h1>{{ __('Check your email') }}</h1>
    <p class="lead">{{ __('We have sent you a confirmation email. Click the link in the email to complete your subscription.') }}</p>
@endsection
