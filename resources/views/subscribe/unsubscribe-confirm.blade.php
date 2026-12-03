@extends('subscribe.layout')

@section('title', __('Confirm Unsubscribe'))
@section('icon', 'leave')

@section('content')
    <h1>{{ __('We are sorry to see you go') }}</h1>

    @if ($topics->isNotEmpty())
        {{-- This person receives one or more categories: leaving some of them is offered next to leaving altogether. --}}
        <p class="lead">{{ __('Choose what you no longer want to receive from :app.', ['app' => \App\Support\Organisation::name()]) }}</p>

        <form action="{{ route('unsubscribe.topics', $subscriber) }}" method="POST">
            @csrf
            <fieldset>
                <legend>{{ __('Only some of it') }}</legend>
                @foreach ($topics as $topic)
                    <label class="choice"><input type="checkbox" name="topics[]" value="{{ $topic->id }}" @checked(in_array($topic->id, (array) old('topics', $suggested), true))> {{ $topic->publicName() }}</label>
                @endforeach
                @error('topics')
                    <p class="error">{{ $message }}</p>
                @enderror
            </fieldset>
            <button type="submit" class="quiet">{{ __('Stop receiving the ones ticked') }}</button>
        </form>

        <hr>

        <form action="{{ route('unsubscribe.confirm', $subscriber) }}" method="POST" style="margin-top: 0">
            @csrf
            <p class="lead" style="margin-bottom: 0">{{ __('Or stop receiving anything at all.') }}</p>
            <button type="submit">{{ __('Unsubscribe from everything') }}</button>
        </form>
    @else
        <p class="lead">{{ __('Do you confirm unsubscription from :app?', ['app' => \App\Support\Organisation::name()]) }}</p>

        <form action="{{ route('unsubscribe.confirm', $subscriber) }}" method="POST">
            @csrf
            <button type="submit">{{ __('Confirm unsubscription') }}</button>
            <a class="button quiet" href="{{ $subscriber->preferencesUrl() }}">{{ __('Receive less instead') }}</a>
        </form>
    @endif
@endsection
