<?php

declare(strict_types=1);

namespace App\Support;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer as SymfonyHtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerAction;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

class HtmlSanitizer
{
    /**
     * Пределы размера текста по единицам: редактор ставит от 0.7em до 1.6em, остальное — вставка из Word и с сайтов
     */
    private const array FONT_SIZES = [
        'em'  => [0.7, 2],
        'rem' => [0.7, 2],
        '%'   => [70, 200],
        'px'  => [10, 32],
        'pt'  => [8, 24],
    ];

    /**
     * Видеохостинги, которые встраивает редактор (resources/js/tiptap.js, toEmbedUrl)
     */
    private const array IFRAME_HOSTS = ['youtube.com', 'youtube-nocookie.com', 'rutube.ru', 'vk.com', 'vkvideo.ru'];

    /**
     * Классы, которые ставит редактор (resources/js/tiptap.js), по тегам
     */
    private const array CLASSES = [
        'a'       => ['user'],
        'details' => ['spoiler'],
        'div'     => ['video', 'hidden'],
        'img'     => ['image', 'sticker'],
        'pre'     => ['code'],
        'table'   => ['table'],
        'video'   => ['video'],
    ];

    private static ?SymfonyHtmlSanitizer $instance = null;

    public static function sanitize(?string $text): string
    {
        // Фильтры разбирают вывод Symfony до декодирования сущностей: в нём атрибуты
        // в двойных кавычках, а кавычки в тексте и значениях закодированы
        $html = self::filterIframes(self::filterStyles(self::filterClasses(self::getInstance()->sanitize((string) $text))));

        // preg_* отдаёт null, упёршись в pcre.backtrack_limit: пустая строка вместо неочищенной.
        // Symfony HtmlSanitizer (через DOMDocument) кодирует безопасные символы как числовые
        // HTML-сущности. Декодируем все кроме &(38), <(60), >(62), "(34) — они нужны в HTML.
        return preg_replace_callback('/&#(\d+);/', static function ($m) {
            $code = (int) $m[1];

            return in_array($code, [34, 38, 60, 62], true) ? $m[0] : mb_chr($code);
        }, $html) ?? '';
    }

    /**
     * Оставляет в style только свойства редактора с допустимыми значениями
     *
     * Symfony чистит атрибуты, но не CSS внутри style: position: fixed и z-index
     * накрывали страницу блоком из комментария, url() подгружал чужой адрес
     */
    private static function filterStyles(string $html): string
    {
        // Задан ли размер у каждого открытого сейчас p и span: em вложенных тегов перемножаются,
        // и десяток 1.6em друг в друге снова дал бы буквы во весь экран. Действует только внешний
        $sizes = [];

        return preg_replace_callback('/<(\/?)(?:p|span)\b([^>]*)>/i', static function (array $match) use (&$sizes): string {
            if ($match[1] !== '') {
                array_pop($sizes);

                return $match[0];
            }

            $isNested = in_array(true, $sizes, true);
            $hasSize = false;

            $tag = preg_replace_callback('/\sstyle="([^"]*)"/i', static function (array $style) use ($isNested, &$hasSize): string {
                $kept = [];

                foreach (explode(';', html_entity_decode($style[1], ENT_QUOTES | ENT_HTML5)) as $declaration) {
                    [$property, $value] = array_map(trim(...), explode(':', $declaration, 2)) + [1 => ''];
                    $property = strtolower($property);

                    if (! self::isStyleAllowed($property, $value) || ($property === 'font-size' && $isNested)) {
                        continue;
                    }

                    $hasSize = $hasSize || $property === 'font-size';
                    $kept[] = $property . ': ' . $value;
                }

                return $kept ? ' style="' . htmlspecialchars(implode('; ', $kept), ENT_QUOTES) . '"' : '';
            }, $match[0]) ?? '';

            $sizes[] = $hasSize;

            return $tag;
        }, $html) ?? '';
    }

    /**
     * Значение, которое мог поставить редактор или вставка из другого текста
     *
     * Свободные значения растягивали страницу буквами в тысячи пикселей и прятали
     * от модератора ссылки: прозрачным цветом или размером в один пиксель
     */
    private static function isStyleAllowed(string $property, string $value): bool
    {
        return match ($property) {
            'text-align' => in_array(strtolower($value), ['left', 'right', 'center', 'justify', 'start', 'end'], true),
            'font-size'  => preg_match('/^(\d{1,3}(?:\.\d{1,4})?)(em|rem|%|px|pt)$/iD', $value, $size)
                && (float) $size[1] >= self::FONT_SIZES[strtolower($size[2])][0]
                && (float) $size[1] <= self::FONT_SIZES[strtolower($size[2])][1],
            // Прозрачность не проходит ни в каком виде: ни rgba, ни #rrggbbaa, ни словом
            'color', 'background-color' => preg_match('/^(?:#(?:[\da-f]{3}|[\da-f]{6})|rgb\(\s*\d{1,3}\s*(?:,\s*\d{1,3}\s*){2}\)|[a-z]{3,20})$/iD', $value)
                && ! in_array(strtolower($value), ['transparent', 'currentcolor', 'inherit', 'initial', 'unset', 'revert'], true),
            default => false,
        };
    }

    /**
     * Оставляет в class только классы редактора для этого тега
     *
     * На сайте подключён Bootstrap, и класс — тот же стиль: position-fixed с w-100
     * и h-100 накрывал страницу, как position: fixed, который снимает filterStyles
     */
    private static function filterClasses(string $html): string
    {
        return preg_replace_callback('/<(\w+)([^>]*?)\sclass="([^"]*)"/i', static function (array $match): string {
            $allowed = self::CLASSES[strtolower($match[1])] ?? [];
            $kept = array_intersect(preg_split('/\s+/', $match[3], -1, PREG_SPLIT_NO_EMPTY) ?: [], $allowed);

            return '<' . $match[1] . $match[2] . ($kept ? ' class="' . implode(' ', $kept) . '"' : '');
        }, $html) ?? '';
    }

    /**
     * Убирает iframe не с видеохостингов
     *
     * Symfony проверяет у src только схему, а общий список хостов для медиа отрезал бы
     * и картинки с других сайтов. Без проверки в запись встраивалась любая страница,
     * в том числе поддельная форма входа
     */
    private static function filterIframes(string $html): string
    {
        return preg_replace_callback('#<iframe\b[^>]*>.*?</iframe>#is', static function (array $match): string {
            preg_match('/\ssrc="([^"]*)"/i', $match[0], $src);

            $url = html_entity_decode($src[1] ?? '', ENT_QUOTES | ENT_HTML5);
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));

            if (parse_url($url, PHP_URL_SCHEME) !== 'https') {
                return '';
            }

            foreach (self::IFRAME_HOSTS as $allowed) {
                if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                    return $match[0];
                }
            }

            return '';
        }, $html) ?? '';
    }

    private static function getInstance(): SymfonyHtmlSanitizer
    {
        if (self::$instance === null) {
            $config = (new HtmlSanitizerConfig())
                // Длину проверяют правила форм. Своя граница Symfony (20 000 байт) резала
                // кириллицу посреди буквы, и длинный текст сохранялся пустой строкой
                ->withMaxInputLength(-1)
                // Неразрешённый тег убирается, текст остаётся: <h2>, <b>, <section> из API
                // или старых клиентов теряли слова, а не только оформление
                ->defaultAction(HtmlSanitizerAction::Block)
                ->dropElement('script')
                ->allowRelativeLinks()
                ->allowRelativeMedias()
                // Текст
                ->allowElement('p', ['style'])
                ->allowElement('span', ['style'])
                ->allowElement('strong')
                ->allowElement('em')
                ->allowElement('u')
                ->allowElement('s')
                ->allowElement('br')
                // Списки
                ->allowElement('ul')
                ->allowElement('ol')
                ->allowElement('li')
                // Таблицы
                ->allowElement('table', ['class'])
                ->allowElement('tbody')
                ->allowElement('tr')
                ->allowElement('th')
                ->allowElement('td')
                // Цитата
                ->allowElement('blockquote')
                ->allowElement('footer')
                // Код
                ->allowElement('pre', ['class'])
                ->allowElement('code')
                // Ссылки и медиа
                ->allowElement('a', ['href', 'class'])
                ->allowElement('img', ['src', 'alt', 'class'])
                ->allowElement('audio', ['src', 'controls'])
                ->allowElement('video', ['src', 'controls', 'preload', 'class'])
                ->allowElement('iframe', ['src', 'allowfullscreen', 'frameborder', 'loading'])
                // Блоки
                ->allowElement('div', ['class'])
                ->allowElement('details', ['class'])
                ->allowElement('summary')
                ->forceHttpsUrls(false);

            self::$instance = new SymfonyHtmlSanitizer($config);
        }

        return self::$instance;
    }
}
