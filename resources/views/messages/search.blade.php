@extends('layout')

@section('title', $user ? __('messages.search_dialogue') : __('messages.search'))

@section('breadcrumb')
    <nav>
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="{{ route('home') }}"><i class="fas fa-home"></i></a></li>
            <li class="breadcrumb-item"><a href="{{ route('messages.index') }}">{{ __('index.messages') }}</a></li>
            @if ($user)
                <li class="breadcrumb-item"><a href="{{ route('messages.talk', ['login' => $login]) }}">{{ $user->id ? __('messages.dialogue_with', ['user' => $user->getName()]) : __('messages.notifications') }}</a></li>
            @endif
            <li class="breadcrumb-item active">{{ __('main.search') }}</li>
        </ol>
    </nav>
@stop

@section('content')
    @include('messages/_search')

    @if ($users->isNotEmpty())
        <div class="section mb-3 shadow dialogue-list">
            @foreach ($users as $item)
                <div class="dialogue-row align-items-center" data-href="{{ route('messages.talk', ['login' => $item->login]) }}">
                    <div class="dialogue-avatar">
                        {{ $item->getAvatar() }}
                        {{ $item->getOnline() }}
                    </div>

                    <div class="dialogue-main">
                        <a href="{{ route('messages.talk', ['login' => $item->login]) }}"><b>{{ $item->getName() }}</b></a>
                        <span class="text-muted">{{ $item->login }}</span>
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    @if ($messages?->isNotEmpty())
        <p>{{ __('messages.found') }}: <b>{{ $messages->total() }}</b></p>

        {{-- Обёртка укорачивает длинные сообщения, как в общем поиске --}}
        <div class="search-results">
            @foreach ($messages as $data)
                <div class="section mb-3 shadow">
                    <div class="user-avatar">
                        @if ($data->author_id)
                            {{ $data->author->getAvatar() }}
                        @else
                            <span class="avatar-default avatar-guest rounded-circle"><i class="fas fa-headset"></i></span>
                        @endif
                    </div>

                    <div class="section-user d-flex align-items-start">
                        <div class="flex-grow-1">
                            @if ($data->type === $data::OUT)
                                {{ __('messages.you') }} →
                            @endif
                            {{ $data->author_id ? $data->author->getProfile() : __('messages.system') }}<br>
                            <small class="section-date text-muted fst-italic">{{ dateFixed($data->created_at) }}</small>
                        </div>

                        <a class="flex-shrink-0" href="{{ route('messages.talk', ['login' => $data->author->exists ? $data->author->login : $data->author_id, 'mid' => $data->id]) }}">{{ __('messages.to_message') }}</a>
                    </div>

                    <div class="section-body border-top">
                        <div class="section-content short-view">
                            <div class="section-message" data-highlight="{{ implode(' ', $words) }}">
                                {{ $data->getText() }}
                            </div>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        {{ $messages->links() }}
    @elseif ($users->isEmpty())
        <div class="section mb-3 shadow">
            <div class="section-body d-flex flex-column align-items-center text-muted py-4">
                <i class="fas fa-search fa-2x mb-2"></i>
                {{ $words ? __('main.empty_found') : __('messages.search_hint', ['count' => \App\Services\SearchService::LIKE_MIN_LENGTH]) }}
            </div>
        </div>
    @endif
@stop
