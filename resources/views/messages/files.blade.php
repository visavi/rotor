@extends('layout')

@section('title', __('messages.files_with', ['user' => $user->getName()]))

@section('breadcrumb')
    <nav>
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="{{ route('home') }}"><i class="fas fa-home"></i></a></li>
            <li class="breadcrumb-item"><a href="{{ route('messages.index') }}">{{ __('index.messages') }}</a></li>
            <li class="breadcrumb-item"><a href="{{ route('messages.talk', ['login' => $login]) }}">{{ __('messages.dialogue') }}</a></li>
            <li class="breadcrumb-item active">{{ __('messages.files') }}</li>
        </ol>
    </nav>
@stop

@section('content')
    <ul class="nav nav-tabs mb-3">
        @foreach ($counts as $key => $count)
            <li class="nav-item">
                <a class="nav-link{{ $key === $type ? ' active' : '' }}" href="{{ route('messages.files', ['login' => $login, 'type' => $key]) }}">
                    {{ __('messages.files_' . $key) }} <span class="badge bg-adaptive">{{ $count }}</span>
                </a>
            </li>
        @endforeach
    </ul>

    @if ($files->isEmpty())
        <div class="section mb-3 shadow">
            <div class="section-body d-flex flex-column align-items-center text-muted py-4">
                <i class="far fa-folder-open fa-2x mb-2"></i>
                {{ __('messages.empty_files') }}
            </div>
        </div>
    @elseif ($type === 'media')
        <div class="media-grid mb-3">
            @foreach ($files as $file)
                <div @class(['media-grid-wide' => $file->isAudio()])>
                    @if ($file->isAudio())
                        <div class="text-break">{{ icons($file->extension) }} <a href="{{ $file->path }}">{{ $file->name }}</a> ({{ formatSize($file->size) }})</div>
                        <audio src="{{ $file->path }}" class="w-100 rounded" preload="none" controls></audio>
                    @else
                        <a class="media-grid-item" href="{{ $file->path }}" data-fancybox="dialogue-files"@if ($file->isVideo()) data-type="html5video"@endif aria-label="{{ $file->name }}">
                            @if ($file->isVideo())
                                <video src="{{ $file->path }}" preload="metadata" tabindex="-1"></video>
                                <span class="slide-play-icon">▶</span>
                            @else
                                <img src="{{ $file->thumbnail(\App\Services\ThumbnailService::SQUARE) }}" alt="{{ $file->name }}" loading="lazy">
                            @endif
                        </a>
                    @endif

                    <a class="small text-muted" href="{{ route('messages.talk', ['login' => $login, 'mid' => $file->relate_id]) }}" title="{{ __('messages.to_message') }}">{{ dateFixed($file->created_at) }}</a>
                </div>
            @endforeach
        </div>
    @else
        <div class="section mb-3 shadow">
            @foreach ($files as $file)
                <div class="d-flex flex-wrap align-items-center column-gap-3 row-gap-1 py-2{{ $loop->last ? '' : ' border-bottom' }}">
                    <span class="text-break">
                        {{ icons((string) $file->extension) }}
                        <a href="{{ $file->path }}">{{ $file->name }}</a> ({{ formatSize($file->size) }})
                    </span>

                    <a class="small text-muted ms-auto" href="{{ route('messages.talk', ['login' => $login, 'mid' => $file->relate_id]) }}" title="{{ __('messages.to_message') }}">{{ dateFixed($file->created_at) }}</a>
                </div>
            @endforeach
        </div>
    @endif

    {{ $files->links() }}
@stop
