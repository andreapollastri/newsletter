@extends('subscribe.layout')

@section('title', __('Already subscribed'))
@section('icon', 'check')
@section('tone', 'ok')

@section('content')
    <h1>{{ __('Already subscribed') }}</h1>
    <p class="lead">{{ __('This email address is already subscribed to our newsletter.') }}</p>
@endsection
