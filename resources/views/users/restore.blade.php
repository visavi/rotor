@extends('layout')

@section('title', __('mails.password_recovery'))

@section('breadcrumb')
    <nav>
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="{{ route('home') }}"><i class="fas fa-home"></i></a></li>
            <li class="breadcrumb-item active">{{ __('mails.password_recovery') }}</li>
        </ol>
    </nav>
@stop

@section('content')
    <div class="section-form mb-3 shadow">
        <div class="section-title"><i class="fas fa-unlock-keyhole"></i> {{ __('mails.password_recovery') }}</div>

        <p>{{ __('mails.restore_confirm') }}</p>

        <form method="post" action="{{ route('restore', ['token' => $token]) }}">
            @csrf
            <button class="btn btn-primary">{{ __('mails.restore') }}</button>
        </form>
    </div>
@stop
