{{-- Общий шаблон страниц ошибок. Код и текст приходят из файла конкретной ошибки:
     @extends('errors/error', ['code' => 404, 'message' => __('errors.not_found')])
     Ошибка до ApplyTheme (битый адрес, большой POST, сбой сессии) темы не имеет —
     layout упал бы на theme:: и превратил её в 500. Такие рисуются без оформления --}}
@extends(array_key_exists('theme', app('view')->getFinder()->getHints()) ? 'layout' : 'errors.minimal')

@section('title', trim(__('errors.error') . ' ' . ($code ?? '')))
@section('description', trim(__('errors.error') . ' ' . ($code ?? '')))
@section('header', '')

@section('content')
    {{-- Пустой каталог картинок не должен превращать страницу ошибки в 500 --}}
    <?php
    // 500 с previous — обёртка над внутренней ошибкой: в её тексте пути и SQL, гостю он не нужен
    $internal = $exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
        && $exception->getStatusCode() === 500
        && $exception->getPrevious();
    $images = glob(public_path('assets/img/errors/*.{gif,png,jpg,jpeg,webp}'), GLOB_BRACE) ?: []; ?>

    <div class="text-center">
        @if ($images)
            <img src="/assets/img/errors/{{ basename($images[array_rand($images)]) }}" alt="error {{ $code ?? '' }}" class="img-fluid">
        @endif

        <h1>{{ trim(__('errors.error') . ' ' . ($code ?? '')) }}!</h1>

        <div class="lead">{{ ($internal ? '' : $exception->getMessage()) ?: ($message ?? '') }}</div>

        <div class="my-3">
            @if (url()->previous() === url()->current())
                <a class="btn btn-primary" href="{{ route('home') }}"><i class="fa fa-arrow-circle-left"></i> {{ __('errors.to_main') }}</a>
            @else
                <a class="btn btn-primary" href="{{ url()->previous() }}"><i class="fa fa-arrow-circle-left"></i> {{ __('errors.return') }}</a>
            @endif
        </div>
    </div>
@stop
