<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Lang;

/**
 * Выбор языка интерфейса
 */
class Locale
{
    /**
     * Языки с письмом справа налево
     */
    private const array RTL = ['ar', 'dv', 'fa', 'he', 'ps', 'ur', 'yi'];

    /**
     * Каталоги переводов модулей-языков
     *
     * @var array<string, string>
     */
    private static array $paths = [];

    /**
     * Кэш списка языков на запрос
     *
     * @var array<int, string>|null
     */
    private static ?array $languages = null;

    /**
     * Ставит язык, откатываясь на язык сайта, если каталога переводов нет
     */
    public static function apply(?string $language): void
    {
        if (! $language || ! in_array($language, self::available(), true)) {
            $language = setting('language', config('app.locale'));
        }

        App::setLocale($language);
    }

    /**
     * Направление письма текущего языка — для атрибута dir
     */
    public static function direction(): string
    {
        return in_array(App::getLocale(), self::RTL, true) ? 'rtl' : 'ltr';
    }

    /**
     * Подменяет стили Vite зеркальными, если язык пишется справа налево
     *
     * Файлы .rtl.css собирает rtlPlugin в vite.config.mjs; у dev-сервера их нет, адреса .scss не меняются
     *
     * @return array<string, string>
     */
    public static function rtlStyles(?string $src, string $url): array
    {
        if (self::direction() === 'ltr' || ! str_ends_with($url, '.css')) {
            return [];
        }

        return ['href' => substr($url, 0, -4) . '.rtl.css'];
    }

    /**
     * Язык из Accept-Language, ближайший к имеющимся переводам
     *
     * Язык сайта идёт первым в кандидатах: без заголовка или без совпадений вернётся он
     */
    public static function fromRequest(Request $request): string
    {
        $languages = array_values(array_unique([
            (string) setting('language', config('app.locale')),
            ...self::available(),
        ]));

        return (string) $request->getPreferredLanguage($languages);
    }

    /**
     * Подключает каталог переводов модуля-языка
     *
     * Файлы не копируются в ядро: загрузчик ищет {path}/{locale}/{group}.php,
     * {path}/{locale}.json и переводы чужих модулей в {path}/vendor/{namespace}/{locale}
     */
    public static function addPath(string $path): void
    {
        self::$paths[$path] = $path;
        self::$languages = null;

        app('translation.loader')->addPath($path);
    }

    /**
     * Каталоги переводов: ядро и модули-языки
     *
     * @return array<int, string>
     */
    public static function paths(): array
    {
        return [resource_path('lang'), ...array_values(self::$paths)];
    }

    /**
     * Каталог переводов языка: в ядре или в модуле-языке
     */
    public static function path(string $language): ?string
    {
        foreach (self::paths() as $path) {
            if (is_dir($path . '/' . $language)) {
                return $path . '/' . $language;
            }
        }

        return null;
    }

    /**
     * Языки, для которых есть каталог переводов
     *
     * @return array<int, string>
     */
    public static function available(): array
    {
        if (self::$languages !== null) {
            return self::$languages;
        }

        $languages = [];
        foreach (self::paths() as $path) {
            foreach (glob($path . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
                $languages[] = basename($dir);
            }
        }

        // vendor — переводы для чужих модулей, не язык
        $languages = array_diff(array_unique($languages), ['vendor']);
        sort($languages);

        return self::$languages = $languages;
    }

    /**
     * Самоназвание языка, без перевода — код
     */
    public static function name(string $language): string
    {
        // Не __(): без своего ключа он вернул бы название запасного языка
        return Lang::hasForLocale('main.lang', $language)
            ? (string) __('main.lang', [], $language)
            : strtoupper($language);
    }

    /**
     * Языки с самоназваниями для выбора: первым язык сайта, остальные по алфавиту
     *
     * Сравнение побайтовое: письменности сами идут группами, расширение intl не нужно
     *
     * @return array<string, string>
     */
    public static function names(): array
    {
        $names = [];
        foreach (self::available() as $language) {
            $names[$language] = self::name($language);
        }

        asort($names, SORT_STRING);

        $default = (string) setting('language', config('app.locale'));

        return isset($names[$default]) ? [$default => $names[$default]] + $names : $names;
    }
}
