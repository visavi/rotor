{{-- Заглушка вместо содержимого 18+, media — высокая, на месте картинки или видео --}}
@use('App\Services\AdultService')

<div class="adult-cover{{ ($media ?? false) ? ' adult-cover-media' : '' }}">
    <i class="fas fa-eye-slash fa-2x"></i>

    @if (AdultService::canConfirm())
        <div>{{ __('main.adult_hidden') }}</div>
        <form action="{{ route('adult') }}" method="post">
            @csrf
            <button class="btn btn-light btn-sm">{{ __('main.adult_confirm') }}</button>
        </form>
    @elseif (auth()->check())
        <div>{{ __('main.adult_minor') }}</div>
    @else
        <div>{{ __('main.adult_hidden') }}</div>
        <a href="{{ route('login') }}" class="btn btn-light btn-sm">{{ __('main.adult_login') }}</a>
    @endif
</div>
