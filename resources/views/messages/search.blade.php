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

        <div class="section mb-3 shadow dialogue-list">
            @foreach ($messages as $data)
                @php
                    $url = route('messages.talk', ['login' => $data->author->exists ? $data->author->login : $data->author_id, 'mid' => $data->id]);
                @endphp

                <div class="dialogue-row" data-href="{{ $url }}">
                    <div class="dialogue-avatar">
                        @if ($data->author_id)
                            {{ $data->author->getAvatar() }}
                        @else
                            <span class="avatar-default avatar-guest rounded-circle"><i class="fas fa-headset"></i></span>
                        @endif
                    </div>

                    <div class="dialogue-main">
                        <div class="dialogue-head">
                            <b>{{ $data->author_id ? $data->author->getName() : __('messages.system') }}</b>
                            <a class="dialogue-date text-muted fst-italic" href="{{ $url }}">{{ dateFixed($data->created_at) }}</a>
                        </div>

                        <div class="dialogue-preview text-muted">
                            @if ($data->type === $data::OUT)
                                {{ __('messages.you') }}:
                            @endif
                            {{ \App\Services\DialogueService::excerpt($data->text, $words) }}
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
                {{ $words ? __('main.empty_found') : __('messages.search_hint', ['count' => \App\Services\DialogueService::MIN_LENGTH]) }}
            </div>
        </div>
    @endif
@stop
