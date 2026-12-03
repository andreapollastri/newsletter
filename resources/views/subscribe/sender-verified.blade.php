@extends('subscribe.layout')

@section('title', __('Sender address'))
@section('icon', $verified ? 'check' : 'alert')
@section('tone', $verified ? 'ok' : 'bad')

@section('content')
    @if ($verified)
        <h1>{{ __('Address confirmed') }}</h1>
        <p class="lead">{{ __('Messages can now be sent from :email.', ['email' => $email]) }}</p>
    @else
        <h1>{{ __('This link has expired') }}</h1>
        <p class="lead">{{ __('Ask for a new one from the senders page.') }}</p>
    @endif
@endsection
