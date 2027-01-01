@php
$files ??= $model->files;
// Список по типу записи — тот же, что проверит сервер
$extensions = \App\Services\FileService::extensions($model->getMorphClass());
$accept = \App\Services\FileService::accept($model->getMorphClass());
@endphp

{{-- Миниатюры перетаскиваются: порядок сразу уходит на сервер, форма записи его не несёт --}}
<div class="attach-list mb-3">
<div class="js-files" data-sortable data-sortable-url="/ajax/file/sort?type={{ $model->getMorphClass() }}">
    @if ($files->isNotEmpty())
        @foreach ($files as $file)
            <span class="js-file" data-key="{{ $file->id }}">
                <span class="thumbnail-wrap sortable-handle" data-sortable-handle title="{{ __('main.drag_reorder') }}">
                    @if ($file->isVideo())
                        <video src="{{ $file->path }}" class="thumbnail" preload="metadata"></video>
                        <span class="slide-play-icon">▶</span>
                    @else
                        <img src="{{ $file->path }}" class="thumbnail" alt="{{ $file->name }}">
                    @endif
                </span>
                <a href="#" data-file-delete data-id="{{ $file->id }}" data-type="{{ $model->getMorphClass() }}"><i class="fas fa-times"></i></a>
            </span>
        @endforeach
    @endif
</div>

@include('app/_attach_more', ['inputId' => 'file'])
</div>

<div class="js-image-template d-none">
    <span class="js-file">
        <span class="thumbnail-wrap sortable-handle" data-sortable-handle title="{{ __('main.drag_reorder') }}"><img src="" alt="" class="thumbnail"></span>
        <a href="#" data-file-delete data-type="{{ $model->getMorphClass() }}" class="js-file-delete"><i class="fas fa-times"></i></a>
    </span>
</div>

<div class="mb-3">
    <label for="file" class="btn btn-sm btn-secondary mb-1 form-label" title="{{ __('main.attach_hint') }}" data-paste-files>
        <input id="file" type="file" name="file" @if ($accept) accept="{{ $accept }}" @endif multiple data-max="{{ setting('maxfiles') }}" data-max-message="{{ __('validator.files_max', ['max' => setting('maxfiles')]) }}" data-max-size="{{ setting('filesize') }}" data-max-size-message="{{ __('validator.size_max', ['size' => formatSize(setting('filesize'))]) }}" data-upload data-id="{{ $model->id ?? 0 }}" data-type="{{ $model->getMorphClass() }}" hidden>
        {{ __('main.attach_image') }}&hellip;
    </label>
</div>

<p class="text-muted fst-italic">
    {{ __('main.max_file_upload') }}: {{ setting('maxfiles') }}<br>
    {{ __('main.max_file_weight') }}: {{ formatSize(setting('filesize')) }}<br>
    {{ __('main.valid_file_extensions') }}: {{ implode(', ', $extensions) }}<br>
    {{ __('main.min_image_size') }}: 100px
</p>
