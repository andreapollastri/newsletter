@extends('subscribe.layout')

@section('title', __('Done'))
@section('icon', 'check')
@section('tone', 'ok')

@section('content')
    <h1>{{ __('Done') }}</h1>
    <p class="lead">{{ __('You will no longer receive: :topics.', ['topics' => $left->map->publicName()->implode(', ')]) }}</p>

    @if ($kept->isNotEmpty())
        <p class="notice">{{ __('You still receive: :topics.', ['topics' => $kept->map->publicName()->implode(', ')]) }}</p>
    @else
        <p class="notice">{{ __('You are still subscribed, and will receive what we send to everyone.') }}</p>
    @endif

    <div class="actions">
        <a class="button quiet" href="{{ $subscriber->preferencesUrl() }}">{{ __('Your preferences') }}</a>
        <a class="button quiet" href="{{ route('unsubscribe', $subscriber) }}">{{ __('Unsubscribe from everything') }}</a>
    </div>
@endsection
