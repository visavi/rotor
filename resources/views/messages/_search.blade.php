{{-- Поиск по сообщениям, $login — собеседник, без него ищет по всем диалогам --}}
<form class="mb-3" action="{{ route('messages.search') }}" method="get">
    @isset($login)
        <input type="hidden" name="login" value="{{ $login }}">
    @endisset

    <div class="input-group">
        <input type="search" class="form-control" name="query" minlength="{{ \App\Services\SearchService::LIKE_MIN_LENGTH }}" maxlength="{{ \App\Services\SearchService::MAX_LENGTH }}" placeholder="{{ isset($login) ? __('messages.search_dialogue') : __('messages.search') }}" aria-label="{{ isset($login) ? __('messages.search_dialogue') : __('messages.search') }}" value="{{ $query ?? '' }}" required>
        <button class="btn btn-primary" aria-label="{{ __('main.search') }}"><i class="fa fa-search"></i></button>
    </div>
</form>
