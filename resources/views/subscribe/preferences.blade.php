@extends('subscribe.layout')

@section('title', __('Your preferences'))
@section('icon', 'sliders')
@section('width', 'wide')

@section('content')
    <h1>{{ __('Your preferences') }}</h1>
    <p class="lead">{{ $subscriber->email }}</p>

    @if (session('saved'))
        <p class="notice ok" role="status">{{ __('Saved. Thank you.') }}</p>
    @endif

    @if ($subscriber->status !== \App\Enums\SubscriberStatus::Confirmed)
        <p class="notice">{{ __('You are not receiving our emails at the moment.') }} @if (\App\Support\Organisation::signUpOpen())<a href="{{ route('subscribe.form') }}">{{ __('Subscribe again') }}</a>@endif</p>
    @else
        <form action="{{ $action }}" method="POST">
            @csrf

            <div>
                <label for="name">{{ __('Name') }}</label>
                <input type="text" name="name" id="name" value="{{ old('name', $subscriber->name) }}" autocomplete="name">
                @error('name')
                    <p class="error">{{ $message }}</p>
                @enderror
            </div>

            <div>
                <label for="locale">{{ __('Language') }}</label>
                <select name="locale" id="locale">
                    @foreach (['it' => 'Italiano', 'en' => 'English', 'fr' => 'Français', 'de' => 'Deutsch', 'es' => 'Español', 'pt' => 'Português'] as $code => $label)
                        <option value="{{ $code }}" @selected(old('locale', $subscriber->locale ?? app()->getLocale()) === $code)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>

            @if ($topics->isNotEmpty())
                <fieldset>
                    <legend>{{ __('What would you like to receive?') }}</legend>
                    @foreach ($topics as $topic)
                        <label class="choice"><input type="checkbox" name="topics[]" value="{{ $topic->id }}" @checked(in_array($topic->id, $chosen, true))> {{ $topic->publicName() }}</label>
                    @endforeach
                </fieldset>
            @endif

            <div>
                <label for="pause">{{ __('Take a break') }}</label>
                <select name="pause" id="pause">
                    <option value="">{{ $subscriber->isPaused() ? __('Start receiving again now') : __('No break') }}</option>
                    @if ($subscriber->isPaused())
                        <option value="keep" selected>{{ __('Paused until :date', ['date' => $subscriber->paused_until->locale(app()->getLocale())->isoFormat('LL')]) }}</option>
                    @endif
                    @foreach ([30, 60, 90] as $days)
                        <option value="{{ $days }}">{{ __('No emails for :days days', ['days' => $days]) }}</option>
                    @endforeach
                </select>
            </div>

            <button type="submit">{{ __('Save') }}</button>
        </form>

        <hr>
        <p class="lead"><a href="{{ route('unsubscribe', $subscriber) }}" style="color: inherit">{{ __('Unsubscribe from everything') }}</a></p>
    @endif
@endsection
