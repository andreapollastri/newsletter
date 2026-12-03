@extends('subscribe.layout')

@section('title', __('Your preferences'))
@section('icon', $sent ? 'mail' : 'alert')

@section('content')
    @if ($sent)
        <h1>{{ __('Check your email') }}</h1>
        <p class="lead">{{ __('If that address is on our list, a new link is on its way.') }}</p>
    @else
        <h1>{{ __('This link has expired') }}</h1>
        <p class="lead">{{ __('Tell us your address and we will send you a new link to your preferences.') }}</p>

        <form action="{{ route('preferences.link') }}" method="POST">
            @csrf
            <div>
                <label for="email">{{ __('Email') }}</label>
                <input type="email" name="email" id="email" required autocomplete="email">
                @error('email')
                    <p class="error">{{ $message }}</p>
                @enderror
            </div>
            <button type="submit">{{ __('Send me the link') }}</button>
        </form>
    @endif
@endsection
