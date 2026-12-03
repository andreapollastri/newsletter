@extends('subscribe.layout')

@section('title', __('Unsubscribe completed'))
@section('icon', 'check')
@section('tone', 'ok')

@section('content')
    <h1>{{ __('Unsubscribe completed') }}</h1>
    <p class="lead">{{ __('You will no longer receive our updates.') }}</p>

    @if ($thanked ?? false)
        <p class="notice ok" role="status">{{ __('Thank you, that helps us do better.') }}</p>
    @elseif (isset($subscriber))
        <hr>
        <form action="{{ route('unsubscribe.reason', $subscriber) }}" method="POST" style="margin-top: 0">
            @csrf
            <fieldset>
                <legend>{{ __('Would you tell us why? (optional)') }}</legend>
                @foreach ($reasons as $key => $label)
                    <label class="choice"><input type="radio" name="reason" value="{{ $key }}" required> {{ $label }}</label>
                @endforeach
            </fieldset>
            <div>
                <label for="comment">{{ __('Anything else?') }}</label>
                <textarea name="comment" id="comment" maxlength="500"></textarea>
            </div>
            <button type="submit" class="quiet">{{ __('Send') }}</button>
        </form>
    @endif
@endsection
