@extends('subscribe.layout')

@section('title', __('Confirm Unsubscribe'))
@section('icon', 'leave')

@section('content')
    <h1>{{ __('We are sorry to see you go') }}</h1>
    <p class="lead">{{ __('Do you confirm unsubscription from :app?', ['app' => \App\Support\Organisation::name()]) }}</p>

    <form action="{{ route('unsubscribe.confirm', $subscriber) }}" method="POST">
        @csrf
        <button type="submit">{{ __('Confirm unsubscription') }}</button>
        <a class="button quiet" href="{{ $subscriber->preferencesUrl() }}">{{ __('Receive less instead') }}</a>
    </form>
@endsection
