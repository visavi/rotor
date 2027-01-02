@extends('layout')

@section('title', __('index.upload_photo'))

@section('breadcrumb')
    <nav>
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="{{ route('home') }}"><i class="fas fa-home"></i></a></li>
            <li class="breadcrumb-item active">{{ __('index.upload_photo') }}</li>
        </ol>
    </nav>
@stop

@section('content')
    <div class="section-form mb-3 shadow">
        <div class="mb-3" data-avatar-current>
            @if (!empty($user->picture) && file_exists(public_path($user->picture)))
                <img src="{{ $user->picture }}" alt="{{ $user->getName() }}" class="img-fluid rounded">
            @else
                <img class="img-fluid rounded" src="/assets/img/images/photo.svg" alt="Photo">
            @endif
        </div>

        <form action="{{ route('pictures.store') }}" method="post" enctype="multipart/form-data" data-photo-form>
            @csrf
            {{-- Область аватара, показывает avatar-crop.js после выбора фото --}}
            <div class="avatar-crop mb-3" data-avatar-crop hidden>
                <p>{{ __('users.avatar_crop') }}</p>
                <div class="avatar-crop-stage"><img alt=""></div>

                <div class="d-flex align-items-center gap-2 mt-2">
                    <button type="button" class="btn btn-link link-secondary fs-5 p-1" data-avatar-action="rotate" title="{{ __('users.avatar_rotate') }}" aria-label="{{ __('users.avatar_rotate') }}"><i class="fas fa-rotate-right"></i></button>
                    <button type="button" class="btn btn-link link-secondary fs-5 p-1" data-avatar-action="zoom-out" title="{{ __('users.avatar_zoom_out') }}" aria-label="{{ __('users.avatar_zoom_out') }}"><i class="fas fa-magnifying-glass-minus"></i></button>
                    <button type="button" class="btn btn-link link-secondary fs-5 p-1" data-avatar-action="zoom-in" title="{{ __('users.avatar_zoom_in') }}" aria-label="{{ __('users.avatar_zoom_in') }}"><i class="fas fa-magnifying-glass-plus"></i></button>
                    <div class="avatar-crop-preview ms-auto" data-avatar-preview></div>
                </div>
            </div>
            @foreach (['x', 'y', 'size', 'rotate'] as $field)
                <input type="hidden" name="crop[{{ $field }}]" data-crop="{{ $field }}">
            @endforeach
            <div class="mb-3{{ hasError('photo') }}">
                <label class="btn btn-sm btn-secondary" for="inputPhoto">
                    <input id="inputPhoto" type="file" name="photo" accept="image/*" hidden>
                    {{ __('users.photo_choose') }}&hellip;
                </label>
                <span class="badge bg-info" data-photo-name></span>
                <div class="invalid-feedback">{{ textError('photo') }}</div>
            </div>
            {{-- Появляется после выбора фото --}}
            <button class="btn btn-primary" data-photo-save hidden>{{ __('main.save') }}</button>
        </form>

        <div class="form-text mt-3">
            {{ __('main.valid_file_extensions') }}: {{ implode(', ', array_intersect(\App\Services\FileService::extensionList('media_extensions'), \App\Models\File::IMAGE_EXTENSIONS)) }}<br>
            {{ __('main.max_file_weight') }}: {{ formatSize(setting('filesize')) }}<br>
            {{ __('main.min_image_size') }}: 100px<br>
            {{ __('users.avatar_generation') }}
        </div>
    </div>
@stop
