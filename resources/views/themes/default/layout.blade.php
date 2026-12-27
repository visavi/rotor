<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ App\Support\Locale::direction() }}" data-bs-theme="{{ request()->cookie('theme') ?? 'light' }}">
<head>
    <meta charset="utf-8">
    @include('app/_theme_detect')
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#2e8cc2">
    <meta name="generator" content="Rotor {{ ROTOR_VERSION }}">
    <meta name="description" content="@yield('description', setting('description'))">
    <meta name="image" content="{{ asset('/assets/img/images/icon.png') }}">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @include('app/_meta_og')
    <title>@yield('title') - {{ setting('title') }}</title>
    <link rel="canonical" href="@yield('canonical', canonicalUrl())">
    <link rel="icon" href="/favicon.ico">
    <link rel="icon" type="image/svg+xml" href="/assets/img/images/icon.svg">
    <link rel="icon" type="image/png" href="/assets/img/images/icon.png" sizes="128x128">
    <link rel="apple-touch-icon" href="/assets/img/images/apple-touch-icon.png">
    @translation
    @vite('resources/css/bootstrap.scss')
    @vite('resources/themes/vendor.scss')
    @vite('resources/themes/default/js/app.js')
    @stack('styles')
    @hook('head')
</head>
<body @class(['app', 'sidebar-mini' => request()->cookie('sidebar') === 'mini']) data-sidebar-mini>

@yield('navbar')
@yield('sidebar')

<main class="app-content">
    @yield('titlebar')
    @yield('flash')

    @section('advertTop')
        <div class="mb-2">
            @hook('advertTop')
        </div>
    @show

    @hook('contentStart')
    @yield('content')
    @hook('contentEnd')
    @section('advertBottom')
        @hook('advertBottom')
    @show
</main>

@yield('footer')
@stack('scripts')
<div class="scrollup"></div>
@hook('footer')
</body>
</html>
