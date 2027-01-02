@extends('layout')

@section('title', __('messages.dialogue_with', ['user' => $user->getName()]))

@section('breadcrumb')
    <nav>
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="{{ route('home') }}"><i class="fas fa-home"></i></a></li>
            <li class="breadcrumb-item"><a href="{{ route('messages.index') }}">{{ __('index.messages') }}</a></li>
            <li class="breadcrumb-item active">{{ __('messages.dialogue') }}</li>
        </ol>
    </nav>
@stop

@section('content')

    {{-- Действия над собеседником одной строкой ссылок, как в теме форума: подарок,
         перевод и прочее от модулей --}}
    <div class="actions-inline d-flex flex-wrap align-items-center column-gap-3 row-gap-1 mb-2">
        @if ($user->exists)
            @hook('messageActions', $user)
        @endif

        <a class="d-inline-flex align-items-center gap-1" href="{{ route('messages.files', ['login' => $login]) }}"><i class="far fa-folder-open"></i> {{ __('messages.files') }}</a>

        <a class="ms-auto d-inline-flex align-items-center gap-1" data-bs-toggle="collapse" href="#dialogue-search" role="button" aria-expanded="false" aria-controls="dialogue-search"><i class="fa fa-search"></i> {{ __('messages.search_dialogue') }}</a>
    </div>
    <hr>

    {{-- Свёрнут, чтобы не сливался с полем нового сообщения --}}
    <div class="collapse" id="dialogue-search">
        @include('messages/_search')
    </div>

    {{-- Новые сообщения сверху, форма над ними. Свёрнута в одно поле,
         пока нечего показывать: после ошибки или с прикреплёнными файлами открыта --}}
    @if ($user->exists)
        @php
            $compact = ! $errors->any() && ! old('msg') && $files->isEmpty();
        @endphp

        <div class="section-form mb-3 shadow">
            <form action="{{ route('messages.send', ['user' => $user->login]) }}" method="post"@if ($compact) data-compact @endif>
                @csrf
                <div class="mb-3 compact-field{{ hasError('msg') }}">
                    <textarea class="form-control tiptap" maxlength="{{ setting('comment_text_max') }}" id="msg" rows="5" name="msg" data-relate-type="{{ \App\Models\Message::$morphName }}" data-relate-id="0" placeholder="{{ __('main.write_message') }}" required>{{ old('msg') }}</textarea>
                    <div class="invalid-feedback">{{ textError('msg') }}</div>
                    <span class="js-textarea-counter"></span>
                </div>

                @include('app/_upload_file', [
                    'model' => App\Models\Message::getModel(),
                    'files' => $files,
                ])

                @if (! isAdmin() && auth()->user()?->point < setting('privatprotect'))
                    {{ getCaptcha() }}
                @endif

                {{-- Кнопки модулей рядом с отправкой --}}
                @hook('messageFormEnd', $user)

                <button class="btn btn-primary">{{ __('main.write') }}</button>
            </form>
        </div>
    @endif

    @if ($messages->isNotEmpty())
        <div class="mb-3">
            @foreach ($messages as $data)
                @php
                    $incoming = $data->type === $data::IN;
                    $author = $incoming ? $data->author : $data->user;
                @endphp

                {{-- Классы section-author / section-date / section-message нужны цитированию --}}
                <div id="message-{{ $data->id }}" class="talk-row{{ $incoming ? '' : ' is-own' }}">
                    <div class="talk-avatar">
                        {{ $author->getAvatar() }}
                        {{ $author->getOnline() }}
                    </div>

                    <div class="section talk-bubble">
                        <div class="talk-head">
                            <span class="talk-name">
                                {{ $author->getProfile() }}

                                @unless ($data->reading)
                                    <span class="badge bg-info">{{ __('messages.new') }}</span>
                                @endunless
                            </span>

                            @if ($incoming)
                                <span class="talk-actions">
                                    @if ($user->exists)
                                        <a href="#" data-quote title="{{ __('main.quote') }}"><i class="fa fa-quote-right text-muted"></i></a>
                                    @endif

                                    <a href="#" data-ajax data-ajax-url="/ajax/complaint" data-ajax-confirm="{{ __('main.confirm_complaint') }}" data-ajax-icon="fa fa-check text-muted" data-type="{{ $data->getMorphClass() }}" data-id="{{ $data->id }}" rel="nofollow" title="{{ __('main.complain') }}"><i class="fa fa-bell text-muted"></i></a>
                                </span>
                            @endif
                        </div>

                        <div class="section-message">
                            {{ $data->getText() }}
                        </div>

                        @include('app/_media_viewer', ['model' => $data])

                        <div class="talk-meta">
                            <span class="section-date text-muted fst-italic" data-date="{{ dateFixed($data->created_at, original: true) }}">
                                {{ dateFixed($data->created_at) }}
                            </span>

                            @unless ($incoming)
                                <i class="fas {{ $data->recipient_read === 0 ? 'fa-check' : 'fa-check-double' }} text-success"
                                   title="{{ $data->recipient_read === 0 ? __('messages.sent') : __('messages.read') }}"></i>
                            @endunless
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        {{-- Счётчик рядом со страницами: без пагинации он один прижат вправо.
             Отступ снизу у счётчика тот же, что у списка страниц, — так они на одной линии --}}
        <div class="d-flex flex-wrap align-items-center column-gap-2">
            {{ $messages->links() }}

            <span class="ms-auto mb-3 text-muted">
                {{ __('main.total') }}: <b>{{ $messages->total() }}</b>
            </span>
        </div>
    @else
        <div class="section mb-3 shadow">
            <div class="section-body d-flex flex-column align-items-center text-muted py-4">
                <i class="far fa-comments fa-2x mb-2"></i>
                {{ __('messages.empty_dialogue') }}
            </div>
        </div>
    @endif

    @if ($messages->isNotEmpty())
        <form class="text-end mb-3" action="{{ route('messages.delete', ['uid' => $user->id]) }}" method="post" data-confirm="{{ __('messages.delete_confirm') }}">
            @csrf
            @method('DELETE')
            <button class="btn btn-sm btn-outline-danger"><i class="fa fa-times"></i> {{ __('messages.delete_talk') }}</button>
        </form>
    @endif
@stop

@push('scripts')
    <script type="module">
        updateMessageCount({{ $countMessages }});
    </script>
@endpush
