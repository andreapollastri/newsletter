@extends('subscribe.layout')

@section('title', __('Subscribe to Newsletter'))
@section('icon', 'mail')

@section('content')
    <h1>{{ __('Subscribe to Newsletter') }}</h1>
    <p class="lead">{{ __('Leave your address: we will send you a link to confirm it.') }}</p>

    <form action="{{ route('subscribe.store') }}" method="POST">
        @csrf
        <input type="hidden" name="locale" value="{{ app()->getLocale() }}">

        <div>
            <label for="email">{{ __('Email *') }}</label>
            <input type="email" name="email" id="email" value="{{ old('email') }}" required autocomplete="email">
            @error('email')
                <p class="error">{{ $message }}</p>
            @enderror
        </div>

        <div>
            <label for="name">{{ __('Name (optional)') }}</label>
            <input type="text" name="name" id="name" value="{{ old('name') }}" autocomplete="name">
            @error('name')
                <p class="error">{{ $message }}</p>
            @enderror
        </div>

        @if ($topics->isNotEmpty())
            <fieldset>
                <legend>{{ __('What would you like to receive?') }}</legend>
                @foreach ($topics as $topic)
                    <label class="choice"><input type="checkbox" name="topics[]" value="{{ $topic->id }}" @checked(in_array($topic->id, (array) old('topics', []), true))> {{ $topic->publicName() }}</label>
                @endforeach
            </fieldset>
        @endif

        {{-- Left empty by people, filled in by programs that fill in every field. --}}
        <div class="trap" aria-hidden="true">
            <label for="website">Website</label>
            <input type="text" name="website" id="website" tabindex="-1" autocomplete="off">
        </div>

        <button type="submit">{{ __('Subscribe') }}</button>

        <p class="hint">{{ __('You can leave at any time with the link at the bottom of every email.') }}</p>
    </form>
@endsection
