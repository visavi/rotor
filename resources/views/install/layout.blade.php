<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ App\Support\Locale::direction() }}" data-bs-theme="{{ request()->cookie('theme') ?? 'light' }}">
<head>
    <meta charset="utf-8">
    @include('app/_theme_detect')
    <meta name="description" content="@yield('description', setting('description'))">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') - {{ setting('title') }}</title>
    @vite('resources/css/bootstrap.scss')
    @vite('resources/themes/vendor.scss')
    @vite('resources/themes/default/js/app.js')
    @stack('styles')
</head>
<body>
    <div class="container-fluid">
        <div class="container mt-3 px-0">
            @include('app/_flash')
        </div>
        @yield('content')
    </div>
    @stack('scripts')
</body>
</html>
