<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\HtmlString;

class HtmlRenderer
{
    /**
     * Обрабатывает HTML для вывода
     */
    public static function html(?string $text, ?string $group = null): HtmlString
    {
        $html = (string) $text;

        $html = self::hidden($html);
        $html = self::images($html, $group);
        $html = self::mentions($html);
        $html = self::links($html);

        return new HtmlString($html);
    }

    /**
     * Экранирует текст с переносами строк
     */
    public static function text(?string $text): HtmlString
    {
        return new HtmlString(nl2br(e((string) $text)));
    }

    /**
     * Скрывает содержимое от гостей
     *
     * @param string|null $stub Чем заменить, по умолчанию — заглушка со ссылкой на вход
     */
    public static function hidden(string $html, ?string $stub = null): string
    {
        if (str_contains($html, 'class="hidden"') && ! auth()->check()) {
            // Заглушка через callback: строка замены preg_replace читала бы $ и \ из перевода как ссылки на группы
            $stub ??= '<div class="hidden"><em>' . __('main.hidden_content', ['url' => route('login')]) . '</em></div>';

            $html = self::replaceHidden($html, $stub);
        }

        return $html;
    }

    /**
     * Заменяет скрытые от гостей блоки, кто бы ни смотрел
     */
    public static function replaceHidden(string $html, string $stub = ''): string
    {
        // Вложенные div считаются рекурсией: ленивый .*? обрывался на первом </div>,
        // и всё после вложенного блока видел гость. HTML после чистки сбалансирован.
        // *+ без возвратов: на длинном блоке им не хватало стека, и пропадал весь текст
        return preg_replace_callback(
            '#<div class="hidden">(?<body>(?:[^<]++|<(?!/?div\b)|<div\b[^>]*>(?&body)</div>)*+)</div>#s',
            static fn (): string => $stub,
            $html
        ) ?? '';
    }

    /**
     * Подключает галерею к изображениям
     *
     * data-type обязателен: тип Fancybox угадывает по адресу, и «картинка» с адресом
     * на .php или .html открывалась фреймом — чужой страницей поверх сайта
     */
    protected static function images(string $html, ?string $group): string
    {
        if ($group && str_contains($html, 'class="image"')) {
            $html = preg_replace(
                '/<img\s([^>]*)class="image"([^>]*)>/i',
                '<img $1class="image" data-fancybox="' . $group . '" data-type="image"$2>',
                $html
            ) ?? $html;
        }

        return $html;
    }

    /**
     * Резолвит имена в упоминаниях
     */
    protected static function mentions(string $html): string
    {
        if (str_contains($html, 'class="user"')) {
            $names = User::names();
            $html = preg_replace_callback(
                '#<a class="user" href="/users/([^"/]+)">@[^<]*</a>#',
                static fn ($m) => '<a class="user" href="/users/' . $m[1] . '">@' . e($names[$m[1]] ?? $m[1]) . '</a>',
                $html
            ) ?? $html;
        }

        return $html;
    }

    /**
     * Открывает внешние ссылки в новой вкладке
     */
    protected static function links(string $html): string
    {
        if (str_contains($html, '<a ')) {
            $siteHost = parse_url(config('app.url'), PHP_URL_HOST);
            $html = preg_replace_callback(
                '/<a\b([^>]*)>/i',
                static fn ($m) => preg_match('/href="([^"]*)"/i', $m[1], $h)
                && ($host = parse_url($h[1], PHP_URL_HOST))
                && $host !== $siteHost
                    ? '<a' . $m[1] . ' target="_blank" rel="noopener nofollow">'
                    : $m[0],
                $html
            ) ?? $html;
        }

        return $html;
    }
}
