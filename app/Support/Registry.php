<?php

declare(strict_types=1);

namespace App\Support;

class Registry
{
    // Morph-типы: название и что тип поддерживает
    public static array $labels = [];
    public static array $complaintTypes = [];
    public static array $fileTypes = [];
    public static array $mediaTypes = [];
    public static array $ratingTypes = [];
    public static array $spamTypes = [];

    // Разделы ядра, в которые модуль встраивает свой контент
    public static array $feeds = [];
    public static array $search = [];
    public static array $stats = [];
    public static array $widgets = [];
    public static array $homepages = [];
    public static array $apiConfig = [];
    public static array $sitemapPages = [];
    public static array $backgroundPaths = [];
    public static array $textFilters = [];
    public static array $faqAbilities = [];
    public static array $faqRewards = [];

    // Обработчики событий
    public static array $onRegisterValidate = [];
    public static array $onRegisterSave = [];
    public static array $onProfileValidate = [];
    public static array $onProfileSave = [];
    public static array $onSettingsValidate = [];
    public static array $onSettingsSave = [];
    public static array $onDeleteUser = [];
    public static array $onAdminDeleteUser = [];
    public static array $onSendMessage = [];
    public static array $onSaveStatistic = [];
    public static array $onAdminLog = [];
    public static array $onPostsRender = [];

    /**
     * Очищает реестр
     *
     * Нужен тестам: обработчики модулей живут в статике весь процесс,
     * иначе хуки одного модуля срабатывают в тестах другого
     */
    public static function flush(): void
    {
        foreach (get_class_vars(static::class) as $property => $value) {
            if (is_array($value)) {
                static::$$property = [];
            }
        }
    }

    /**
     * Регистрирует обработчик жалобы на контент типа $type
     */
    public static function complaint(string $type, callable $handler): void
    {
        static::$complaintTypes[$type] = $handler;
    }

    /**
     * Помечает тип как поддерживающий загрузку файлов (не медиа)
     */
    public static function fileType(string $morphName): void
    {
        static::$fileTypes[] = $morphName;
    }

    /**
     * Помечает тип как поддерживающий загрузку медиафайлов (фото/видео)
     */
    public static function mediaType(string $morphName): void
    {
        static::$mediaTypes[] = $morphName;
    }

    /**
     * Помечает тип как поддерживающий рейтинг
     */
    public static function ratingType(string $morphName): void
    {
        static::$ratingTypes[] = $morphName;
    }

    /**
     * Регистрирует отображаемое название для morph-типа
     *
     * Хранится ключ перевода, переводится при выводе: module.php подключается
     * до выбора языка пользователя, и __() там вернул бы строку на языке сайта
     */
    public static function setLabel(string $morphName, string $label): void
    {
        static::$labels[$morphName] = $label;
    }

    /**
     * Отображаемое название morph-типа на текущем языке
     */
    public static function label(string $morphName): ?string
    {
        $label = static::$labels[$morphName] ?? null;
        if ($label === null) {
            return null;
        }

        // Старый модуль отдаёт готовый текст; совпав с именем файла
        // переводов (users, main), он вернул бы из __() целый массив
        $translated = __($label);

        return is_string($translated) ? $translated : $label;
    }

    /**
     * Регистрирует тип как источник спама (метка в админке берётся из labels)
     */
    public static function spamType(string $morphName): void
    {
        static::$spamTypes[] = $morphName;
    }

    /**
     * Регистрирует страницу sitemap с её генератором
     */
    public static function sitemap(string $key, callable $handler): void
    {
        static::$sitemapPages[$key] = $handler;
    }

    /**
     * Регистрирует колбэк на удаление пользователя
     */
    public static function onDeleteUser(callable $handler): void
    {
        static::$onDeleteUser[] = $handler;
    }

    /**
     * Регистрирует колбэк на удаление пользователя администратором
     */
    public static function onAdminDeleteUser(callable $handler): void
    {
        static::$onAdminDeleteUser[] = $handler;
    }

    /**
     * Регистрирует колбэк на сохранение статистики посещений
     *
     * Колбэк вида fn(bool $newHost, int $hits): void
     */
    public static function onSaveStatistic(callable $handler): void
    {
        static::$onSaveStatistic[] = $handler;
    }

    /**
     * Регистрирует колбэк на отправку приватного сообщения
     *
     * Колбэк вида fn(Message $message, User $user): void, где $user — получатель.
     * Вызывается после создания диалогов и увеличения счётчика непрочитанных
     */
    public static function onSendMessage(callable $handler): void
    {
        static::$onSendMessage[] = $handler;
    }

    /**
     * Помечает пути как фоновые
     *
     * Клиент опрашивает их сам, без участия человека, поэтому визит по ним
     * не сохраняется и пользователь не поднимается в онлайне
     */
    public static function backgroundPath(string ...$paths): void
    {
        static::$backgroundPaths = [...static::$backgroundPaths, ...$paths];
    }

    /**
     * Регистрирует фильтр пользовательского текста
     *
     * Колбэк вида fn(string $text): string. Применяется при выводе: касты
     * HtmlCast и TextCast зовут filterText() на каждое чтение атрибута,
     * поэтому в базе остаётся оригинал и фильтр обратим. Колбэк должен быть
     * дешёвым — данные для него кешировать
     */
    public static function textFilter(callable $filter): void
    {
        static::$textFilters[] = $filter;
    }

    /**
     * Прогоняет текст через фильтры модулей в порядке регистрации
     */
    public static function filterText(string $text): string
    {
        if ($text === '') {
            return $text;
        }

        foreach (static::$textFilters as $filter) {
            $text = $filter($text);
        }

        return $text;
    }

    /**
     * Регистрирует колбэк логирования действий администратора
     *
     * Колбэк вида fn(Request $request): void — вызывается после отправки ответа
     */
    public static function onAdminLog(callable $handler): void
    {
        static::$onAdminLog[] = $handler;
    }

    /**
     * Регистрирует колбэк валидации при сохранении профиля пользователя
     *
     * Колбэк вида fn(User $user, Request $request, \Illuminate\Validation\Validator $validator, bool $strict): void
     * зовётся в after() FormRequest; ошибку добавляет $validator->errors()->add('поле', 'текст').
     * $strict = false, когда профиль сохраняет администратор — обязательность полей не проверяется
     */
    public static function onProfileValidate(callable $handler): void
    {
        static::$onProfileValidate[] = $handler;
    }

    /**
     * Регистрирует колбэк сохранения данных профиля пользователя
     *
     * Колбэк вида fn(User $user, Request $request): void — вызывается после успешной валидации
     */
    public static function onProfileSave(callable $handler): void
    {
        static::$onProfileSave[] = $handler;
    }

    /**
     * Регистрирует колбэк валидации при сохранении настроек пользователя
     *
     * Колбэк вида fn(User $user, Request $request, \Illuminate\Validation\Validator $validator): void
     * зовётся в after() FormRequest; ошибку добавляет $validator->errors()->add('поле', 'текст')
     */
    public static function onSettingsValidate(callable $handler): void
    {
        static::$onSettingsValidate[] = $handler;
    }

    /**
     * Регистрирует колбэк сохранения настроек пользователя
     *
     * Колбэк вида fn(User $user, Request $request): void — вызывается после успешной валидации
     */
    public static function onSettingsSave(callable $handler): void
    {
        static::$onSettingsSave[] = $handler;
    }

    /**
     * Регистрирует колбэк валидации полей модуля при регистрации
     *
     * Колбэк вида fn(Request $request, \Illuminate\Validation\Validator $validator): void — пользователя ещё нет.
     * Зовётся в after() FormRequest на сайте и в API; ошибку добавляет $validator->errors()->add('поле', 'текст')
     */
    public static function onRegisterValidate(callable $handler): void
    {
        static::$onRegisterValidate[] = $handler;
    }

    /**
     * Регистрирует колбэк сохранения полей модуля после регистрации
     *
     * Колбэк вида fn(User $user, Request $request): void — пользователь уже создан
     */
    public static function onRegisterSave(callable $handler): void
    {
        static::$onRegisterSave[] = $handler;
    }

    /**
     * Регистрирует модель как источник ленты
     *
     * @param array $config ['with' => [], 'view' => '', 'scope' => ?Closure, 'poll' => ?Closure]
     */
    public static function feed(string $class, array $config): void
    {
        /** @var class-string $class */
        $morphName = $class::$morphName;
        static::$feeds[$morphName] = ['class' => $class] + $config;
    }

    /**
     * Регистрирует обработчик записей, которые сейчас будут выведены
     *
     * Записи из кеша приходят без события retrieved: здесь модуль получает
     * их номера, чтобы загрузить своё для всего списка одним запросом.
     * fn(array<string, array<int, int>> $posts) — тип записи => номера
     */
    public static function onPostsRender(callable $handler): void
    {
        static::$onPostsRender[] = $handler;
    }

    /**
     * Сообщает модулям, какие записи сейчас будут выведены
     *
     * Зовёт тот, кто выводит записи из своего кеша: лента, блоки главной
     *
     * @param array<string, array<int, int>> $posts тип записи => номера
     */
    public static function announcePosts(array $posts): void
    {
        foreach (static::$onPostsRender as $handler) {
            $handler($posts);
        }
    }

    /**
     * Регистрирует секцию модуля в /api/config
     *
     * Настройки лежат в общей таблице плоским списком, поэтому ядро не знает,
     * какие из них принадлежат модулю и какие безопасно отдавать наружу —
     * модуль объявляет это сам
     *
     * @param array<string, mixed> $settings [ключ в ответе => имя настройки либо готовое значение]
     */
    public static function apiConfig(string $section, array $settings): void
    {
        static::$apiConfig[$section] = $settings;
    }

    /**
     * Регистрирует счётчик раздела для /api/stats
     *
     * Колбэки вида fn(): int — всего записей и сколько из них за сутки. Ядро о
     * разделах модулей не знает, поэтому счётчики приходят от самого модуля
     */
    public static function stat(string $section, callable $handler, ?callable $today = null): void
    {
        static::$stats[$section] = ['total' => $handler, 'today' => $today];
    }

    /**
     * Регистрирует виджет на главной странице админки
     *
     * Колбэк вида fn(int $days): ?array получает глубину графика и возвращает
     * ['label' => string, 'value' => int, 'series' => int[]] и по желанию
     * ['previous' => int, 'icon' => string, 'color' => string,
     *  'type' => 'line'|'bar', 'url' => ?string, 'level' => User::EDITOR,
     *  'days' => int, 'inverse' => bool, 'unit' => ?string]
     * Ряд — массив чисел либо несколько серий от DashboardService::trends().
     * inverse красит рост красным: для ошибок и жалоб рост — плохая новость.
     * unit подписывает единицу измерения — рубли у денежных виджетов
     * либо null, если выводить нечего. Значение, ряд и итог прошлого периода
     * отдаёт DashboardService::trend($query, $days). Период приходит
     * аргументом, а не берётся из константы: так модуль переживёт смену
     * глубины графиков. Виджету с иной глубиной достаточно вернуть свой days —
     * подпись на плитке возьмётся из него. Вызывается лениво: маршрутов и переводов в момент
     * загрузки модуля ещё нет
     *
     * Уровень отсекает виджет от админов ниже рангом, по умолчанию editor.
     * Порядок и видимость админ меняет в панели; priority задаёт лишь место
     * виджета, пока его не настроили. Колбэк, бросивший исключение, теряет
     * свой виджет, но не роняет панель
     */
    public static function widget(string $key, callable $widget, int $priority = 0): void
    {
        static::$widgets[$key] = ['handler' => $widget, 'priority' => $priority];
    }

    /**
     * Регистрирует главную страницу сайта
     *
     * Модуль только предлагает главную: показывается та, что выбрана в настройках
     * сайта. Выключенный модуль её не регистрирует, и на главной снова лента.
     * Метка — ключ перевода, колбэк вида fn(): View — содержимое страницы
     */
    public static function homepage(string $key, string $label, callable $view): void
    {
        static::$homepages[$key] = ['label' => $label, 'view' => $view];
    }

    /**
     * Регистрирует модель в полнотекстовом поиске: метка, шаблон и eager-загрузки
     */
    public static function search(string $class, string $view, array $with = []): void
    {
        /** @var class-string $class */
        $morphName = $class::$morphName;
        static::$search[$morphName] = ['class' => $class, 'view' => $view, 'with' => $with];
    }

    /**
     * Регистрирует строку FAQ «что открывает актив»
     *
     * Метка — ключ перевода, порог — имя настройки: оба читаются при выводе,
     * строка с пустым порогом не показывается
     */
    public static function faqAbility(string $label, string $point): void
    {
        static::$faqAbilities[] = ['label' => $label, 'point' => $point];
    }

    /**
     * Регистрирует строку FAQ «за что начисляют актив и деньги»
     *
     * Метка — ключ перевода, суммы — имена настроек: читаются при выводе,
     * строка без обеих сумм не показывается
     */
    public static function faqReward(string $label, ?string $point, ?string $money = null): void
    {
        static::$faqRewards[] = ['label' => $label, 'point' => $point, 'money' => $money];
    }
}
