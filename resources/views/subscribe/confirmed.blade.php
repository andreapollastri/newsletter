@extends('subscribe.layout')

@section('title', __('Subscription confirmed!'))
@section('icon', 'check')
@section('tone', 'ok')

@section('content')
    <h1>{{ __('Subscription confirmed!') }}</h1>
    <p class="lead">{{ __('Thank you for confirming your subscription. You will receive our updates soon.') }}</p>

    @isset($subscriber)
        <div class="actions">
            <a class="button quiet" href="{{ $subscriber->preferencesUrl() }}">{{ __('Choose what you receive') }}</a>
        </div>
    @endisset
@endsection
