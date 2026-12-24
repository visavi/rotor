<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\HtmlSanitizer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Длина текста без HTML-тегов
 *
 * Для полей редактора: min/max у Laravel считают разметку вместе с текстом.
 * Размер вместе с разметкой ограничен колонкой text: MySQL в нестрогом режиме обрезал бы
 * запись посреди тега, и незакрытый тег прятал остаток страницы.
 * Пустое значение правило пропускает — обязательность задаёт required
 */
readonly class TextLengthRule implements ValidationRule
{
    public function __construct(
        private int $min,
        private int $max,
        private int $maxBytes = 65535,
    ) {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_scalar($value)) {
            $fail(__('validator.text'));

            return;
        }

        // Чистка удлиняет текст: <br> становится <br />, кавычка — &#34;. Исходный размер проверяется
        // первым, чтобы не чистить заведомо лишнее
        if ($this->isColumnLimited()
            && (strlen((string) $value) > $this->maxBytes || strlen(HtmlSanitizer::sanitize((string) $value)) > $this->maxBytes)
        ) {
            $fail(__('validator.text_markup'));

            return;
        }

        $length = mb_strlen(strip_tags((string) $value), 'utf-8');

        if ($length < $this->min) {
            $fail(__('validator.length_min', ['length' => $this->min]));
        } elseif ($length > $this->max) {
            $fail(__('validator.length_max', ['length' => $this->max]));
        }
    }

    /**
     * В PostgreSQL у колонки text предела нет
     */
    private function isColumnLimited(): bool
    {
        return in_array(config('database.default'), ['mysql', 'mariadb'], true);
    }
}
