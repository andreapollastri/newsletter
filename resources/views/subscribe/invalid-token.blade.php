@extends('subscribe.layout')

@section('title', __('Invalid link'))
@section('icon', 'alert')
@section('tone', 'bad')

@section('content')
    <h1>{{ __('Invalid link') }}</h1>
    <p class="lead">{{ __('The confirmation link is invalid or has already been used.') }}</p>

    @if (\App\Support\Organisation::signUpOpen())
        <div class="actions">
            <a class="button quiet" href="{{ route('subscribe.form') }}">{{ __('Subscribe again') }}</a>
        </div>
    @endif
@endsection
