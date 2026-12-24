<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Intervention\Gif\Decoder;
use Throwable;

/**
 * Сколько памяти займёт картинка после распаковки
 *
 * Сжатый файл в сотню килобайт разворачивается в сотни мегабайт, и memory_limit
 * системную libgd не останавливает. Размеры берутся из заголовка, без распаковки
 */
readonly class ImagePixelsRule implements ValidationRule
{
    /** Снимок на 50 мегапикселей проходит */
    private const int MAX_PIXELS = 52_000_000;

    /** Все кадры анимации вместе */
    private const int MAX_ANIMATION_PIXELS = 100_000_000;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! str_starts_with((string) $value->getMimeType(), 'image')) {
            return;
        }

        [$width, $height, $type] = @getimagesize($value->getPathname()) ?: [0, 0, 0];
        $pixels = $width * $height;

        if ($pixels > self::MAX_PIXELS
            || ($type === IMAGETYPE_GIF && $pixels * $this->frames($value->getPathname()) > self::MAX_ANIMATION_PIXELS)
        ) {
            $fail(__('validator.weight_pixels'));
        }
    }

    /**
     * Число кадров gif: разбираются только блоки файла, сами кадры не распаковываются
     */
    private function frames(string $path): int
    {
        try {
            return max(1, count(Decoder::decode($path)->frames()));
        } catch (Throwable) {
            return 1;
        }
    }
}
