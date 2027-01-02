<?php

declare(strict_types=1);

namespace App\Http\Requests\User;

use App\Rules\ImageDimensionsRule;
use App\Rules\ImagePixelsRule;
use App\Services\FileService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Фото профиля: одни правила на сайт и API
 *
 * Только картинка: из неё режется аватар, видео из медиа-расширений не подойдёт
 */
class PhotoRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'photo' => [
                'required',
                'image',
                'max:' . FileService::maxFileSize(),
                // Фото сохраняется с расширением клиента: картинка с именем x.html прошла бы mimes
                'extensions:' . implode(',', FileService::extensionList('media_extensions')),
                'mimes:' . implode(',', FileService::extensionList('media_extensions')),
                new ImageDimensionsRule(100),
                new ImagePixelsRule(),
            ],
            // Область аватара на фото после поворота, без неё берётся середина
            'crop'        => ['nullable', 'array'],
            'crop.x'      => ['nullable', 'integer', 'min:0'],
            'crop.y'      => ['nullable', 'integer', 'min:0'],
            'crop.size'   => ['nullable', 'integer', 'min:1'],
            'crop.rotate' => ['nullable', 'integer', 'in:0,90,180,270'],
        ];
    }

    public function messages(): array
    {
        return [
            'photo.required'   => __('validator.image_upload_failed'),
            'photo.uploaded'   => __('validator.image_upload_failed'),
            'photo.image'      => __('validator.extension'),
            'photo.mimes'      => __('validator.extension'),
            'photo.extensions' => __('validator.extension'),
            'photo.max'        => __('validator.size_max', ['size' => formatSize(setting('filesize'))]),
        ];
    }
}
