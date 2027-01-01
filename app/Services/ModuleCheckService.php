<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Registry;
use Illuminate\Container\Attributes\Authenticated;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use ParseError;
use ReflectionAttribute;
use ReflectionFunction;
use Symfony\Component\Finder\Finder;
use Throwable;

/**
 * Проверка модуля без phpunit и phpstan: в архиве релиза их нет
 *
 * Модуль может быть выключен или ещё не установлен, поэтому его файлы читаются с диска,
 * а классы, хуки и функции сверяются с самим ядром, а не со списком здесь
 */
class ModuleCheckService
{
    /**
     * Ширина колонки relate_type
     */
    private const int MORPH_NAME_LENGTH = 20;

    /**
     * Запреты в коде: [шаблон, пояснение, ошибка или предупреждение]
     */
    private const array CODE_RULES = [
        ['/\bSITETIME\b/', 'SITETIME удаляется в 15.0. Даты — колонки dateTime и now()', true],
        ['/\$_(GET|POST|REQUEST|COOKIE|FILES)\b/', 'Данные запроса — из FormRequest ($request->validated()) или Request $request', true],
        ['/(?<![\w>:$\\\\])(?<!function )(dd|dump|var_dump|print_r)\s*\((?!.*,\s*true\s*\))/', 'Отладочный вывод остался в коде — удалите', true],
        ['/(create|update|fill|insert)\(\s*(\$request|request\(\))->(all|input|post)\(\s*\)/', 'В базу попадут любые поля из запроса. Берите $request->validated()', true],
        ['/(DB::(raw|select|statement|update|insert|delete)|->(whereRaw|orWhereRaw|selectRaw|orderByRaw|havingRaw|groupByRaw))\(\s*("[^"]*(\$\w|\{\$)|\'[^\']*\'\s*\.\s*\$)/', 'В SQL подставлена переменная. Если в ней данные из запроса — это уязвимость, передайте параметром: whereRaw(\'field = ?\', [$value])', false],
        ['/new HtmlString\(\s*view\((?!.*->render\(\))/', 'HtmlString ждёт строку: добавьте ->render()', true],
    ];

    /**
     * Запреты в шаблонах
     */
    private const array VIEW_RULES = [
        ['/\son[a-z]+="(?:return\s+)?[a-zA-Z_]\w*\(/', 'Функция в onclick/onsubmit. Подтверждение — data-confirm="Вопрос?", свой скрипт — слушателем через @push(\'scripts\')', false],
        ['/\{!!\s*(\$[\w>\-\[\]\'"]+|old\([^)]*\)|request\([^)]*\)[^!]*)\s*!!\}/', 'Вывод без экранирования. Если в нём текст пользователя — это уязвимость: обычный текст выводит {{ }}, текст из редактора — renderHtml()', false],
    ];

    private string $name;

    private string $key;

    private string $path;

    /**
     * @var list<array{error: bool, place: string, message: string}>
     */
    private array $issues;

    public function __construct(private readonly Router $router)
    {
    }

    /**
     * Проверяет модуль, пустой список — замечаний нет
     *
     * @return list<array{error: bool, place: string, message: string}>
     */
    public function check(string $name): array
    {
        $this->name = $name;
        $this->key = Str::snake($name);
        $this->path = base_path('modules/' . $name);
        $this->issues = [];

        if (! preg_match('/^[A-Z][A-Za-z0-9]*$/', $name) || ! is_dir($this->path)) {
            $this->error('modules/' . $name, 'Каталога модуля нет. Имя пишется как каталог, с заглавной буквы: MyModule');

            return $this->issues;
        }

        // Дальше файлы подключаются: с синтаксической ошибкой это уронило бы саму проверку
        if (! $this->checkSyntax()) {
            return $this->issues;
        }

        $this->checkClasses();
        $this->checkCode();
        $this->checkHooks();
        $this->checkViews();
        $this->checkTranslations();
        $this->checkMigrations();

        // Файлы ниже исполняются. С ненайденными классами это упало бы без внятной причины
        if (! array_filter($this->issues, static fn (array $issue): bool => $issue['error'])) {
            $this->checkConfig();

            if ($this->bootModule()) {
                $this->checkRoutes();
            }
        }

        $this->checkExtraFiles();

        return $this->issues;
    }

    /**
     * Синтаксис PHP и шаблонов
     */
    private function checkSyntax(): bool
    {
        foreach ($this->files() as $file => $content) {
            $blade = str_ends_with($file, '.blade.php');

            try {
                token_get_all($blade ? Blade::compileString($content) : $content, TOKEN_PARSE);
            } catch (ParseError $e) {
                // Строка скомпилированного шаблона с исходной совпадает не всегда
                $this->error($file . ($blade ? '' : ':' . $e->getLine()), 'Синтаксическая ошибка' . ($blade ? ' в шаблоне, проверьте парность @if/@endif, @foreach/@endforeach' : '') . ': ' . $e->getMessage());
            } catch (Throwable $e) {
                $this->error($file, 'Шаблон не компилируется: ' . $e->getMessage());
            }
        }

        return $this->issues === [];
    }

    /**
     * Классы модуля лежат там, где их ищет автозагрузка, а классы из use существуют
     */
    private function checkClasses(): void
    {
        foreach ($this->files(['*.php'], ['resources', 'database', 'Tests']) as $file => $content) {
            if (str_contains($file, '/') && preg_match('/^(?:(?:final|abstract|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w+)/m', $content, $class)) {
                $namespace = preg_match('/^namespace\s+([\w\\\\]+)\s*;/m', $content, $match) ? $match[1] : '';
                $expected = 'Modules\\' . $this->name . '\\' . str_replace('/', '\\', substr($file, 0, -4));

                if ($namespace . '\\' . $class[1] !== $expected) {
                    $this->error($file, sprintf('Класс %s не найдётся автозагрузкой: по этому пути ожидается %s, с учётом регистра', $namespace . '\\' . $class[1], $expected));
                }
            }

            preg_match_all('/^use\s+((?:App|Illuminate|Modules\\\\' . $this->name . ')\\\\[\w\\\\]+)(?:\s+as\s+\w+)?;/m', $content, $uses, PREG_OFFSET_CAPTURE);

            foreach ($uses[1] as [$class, $offset]) {
                if (! $this->classExists($class)) {
                    $this->error($file . ':' . $this->line($content, $offset), 'Класса ' . $class . ' нет. Проверьте имя и пространство имён');
                }
            }
        }
    }

    /**
     * Свой класс ищется по файлу: загрузка недописанного класса может оборвать проверку
     */
    private function classExists(string $class): bool
    {
        if (str_starts_with($class, 'Modules\\')) {
            return is_file(base_path('modules/' . str_replace('\\', '/', Str::after($class, 'Modules\\')) . '.php'));
        }

        return class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class);
    }

    /**
     * Запрещённые приёмы и устаревшие функции ядра
     */
    private function checkCode(): void
    {
        $deprecated = $this->deprecatedFunctions();

        foreach ($this->files(['*.php'], ['Tests', 'resources/lang']) as $file => $content) {
            $blade = str_ends_with($file, '.blade.php');

            foreach (explode("\n", $content) as $index => $line) {
                // Комментарии объясняют запреты и сами упоминают запрещённое
                if (preg_match('~^\s*(//|\*|/\*|\{\{--)~', $line)) {
                    continue;
                }

                $place = $file . ':' . ($index + 1);

                foreach ($blade ? [...self::CODE_RULES, ...self::VIEW_RULES] : self::CODE_RULES as [$pattern, $message, $error]) {
                    if (preg_match($pattern, $line)) {
                        $this->add($error, $place, $message);
                    }
                }

                preg_match_all('/(?<![\w>:$\\\\])(?<!function )(\w+)\s*\(/', $line, $calls);

                foreach (array_unique($calls[1]) as $function) {
                    if (isset($deprecated[strtolower($function)])) {
                        $this->warning($place, trim(sprintf('Функция %s() устарела. %s', $function, $deprecated[strtolower($function)])));
                    }
                }
            }
        }
    }

    /**
     * Функции ядра с пометкой @deprecated и её текстом
     *
     * @return array<string, string>
     */
    private function deprecatedFunctions(): array
    {
        $result = [];

        foreach (get_defined_functions()['user'] as $function) {
            $reflection = new ReflectionFunction($function);

            if ($reflection->getFileName() !== app_path('helpers.php')) {
                continue;
            }

            if (preg_match('/@deprecated\s*(.*)/', (string) $reflection->getDocComment(), $match)) {
                $result[$function] = rtrim($match[1], ' */');
            }
        }

        return $result;
    }

    /**
     * Точки вставки и методы Registry существуют: на незнакомое имя хук молча ничего не выведет
     */
    private function checkHooks(): void
    {
        $known = $this->knownHooks();

        foreach ($this->files(['*.php'], ['Tests', 'resources']) as $file => $content) {
            preg_match_all("/\bHook::add\(\s*'([^']+)'/", $content, $hooks, PREG_OFFSET_CAPTURE);

            foreach ($hooks[1] as [$hook, $offset]) {
                if (! isset($known[$hook])) {
                    $this->warning($file . ':' . $this->line($content, $offset), sprintf('Хука %s в шаблонах нет, блок не появится.%s', $hook, $this->suggest($hook, array_keys($known))));
                }
            }

            preg_match_all('/\bRegistry::(\w+)\(/', $content, $methods, PREG_OFFSET_CAPTURE);

            foreach ($methods[1] as [$method, $offset]) {
                if (str_contains($content, 'use ' . Registry::class . ';') && ! method_exists(Registry::class, $method)) {
                    $this->error($file . ':' . $this->line($content, $offset), sprintf('Метода Registry::%s() нет.%s', $method, $this->suggest($method, get_class_methods(Registry::class))));
                }
            }
        }
    }

    /**
     * Имена хуков из шаблонов ядра, тем и модулей
     *
     * @return array<string, true>
     */
    private function knownHooks(): array
    {
        $dirs = [app_path(), resource_path('views'), resource_path('custom'), public_path('themes'), ...glob(base_path('modules/*'), GLOB_ONLYDIR) ?: []];
        $known = [];

        $files = Finder::create()->files()->name('*.php')->in(array_filter($dirs, is_dir(...)))->followLinks()->notPath(['vendor', 'laravel-docs']);

        foreach ($files as $file) {
            preg_match_all("/(?:@hook|\bHook::(?:call|has))\(\s*'([^']+)'/", $file->getContents(), $matches);
            $known += array_fill_keys($matches[1], true);
        }

        return $known;
    }

    /**
     * Шаблоны на месте, формы защищены от подделки запроса
     */
    private function checkViews(): void
    {
        foreach ($this->files(['*.php'], ['Tests', 'resources/lang']) as $file => $content) {
            preg_match_all("/(?:\bview|\bmake|@include(?:If)?|@extends|@each)\(\s*'([\w\-]+)::([\w\-.\/]+)'(?!\s*\.)|'view'\s*=>\s*'([\w\-]+)::([\w\-.\/]+)'/", $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);

            foreach ($matches as $match) {
                $namespace = (string) ($match[1][0] ?? $match[3][0]);
                $view = (string) ($match[2][0] ?? $match[4][0]);
                $place = $file . ':' . $this->line($content, $match[0][1]);

                if ($namespace !== $this->key) {
                    // my-notes:: и MyNotes:: вместо my_notes::
                    if (Str::snake(Str::studly($namespace)) === $this->key) {
                        $this->error($place, sprintf('Шаблоны модуля адресуются через %s::, а не %s::', $this->key, $namespace));
                    }

                    continue;
                }

                $target = 'resources/views/' . str_replace('.', '/', $view) . '.blade.php';

                if (! is_file($this->path . '/' . $target)) {
                    $this->error($place, sprintf('Шаблона %s::%s нет, ожидается файл %s', $namespace, $view, $target));
                }
            }

            if (! str_ends_with($file, '.blade.php')) {
                continue;
            }

            preg_match_all('/<form\b(?:[^>]|(?<=[-=])>)*\bmethod=["\']post["\'].*?<\/form>/is', $content, $forms, PREG_OFFSET_CAPTURE);

            foreach ($forms[0] as [$form, $offset]) {
                if (! preg_match('/@csrf|csrf_field|name="_token"/', $form)) {
                    $this->error($file . ':' . $this->line($content, $offset), 'В форме нет @csrf: отправка закончится ошибкой 419');
                }
            }
        }
    }

    /**
     * Ключи из кода есть в переводах, языки модуля не расходятся
     */
    private function checkTranslations(): void
    {
        $locales = [];

        foreach (glob($this->path . '/resources/lang/*/*.php') ?: [] as $file) {
            try {
                $lines = include $file;
            } catch (Throwable $e) {
                $this->error('resources/lang/' . basename(dirname($file)) . '/' . basename($file), 'Файл не подключается: ' . $e->getMessage());

                continue;
            }

            $locales[basename(dirname($file))][basename($file, '.php')] = is_array($lines) ? $lines : [];
        }

        // Язык, в котором ключ обязан быть: ru, а у модуля без русского — первый попавшийся
        $main = isset($locales['ru']) ? 'ru' : array_key_first($locales);

        foreach ($this->files(['*.php'], ['Tests', 'resources/lang']) as $file => $content) {
            preg_match_all("/(?:\b__|\btrans|\btrans_choice|@lang)\(\s*'((?:([\w\-]+)::)?[a-z_]+\.[\w.\-]+)'(?!\s*\.)/", $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);

            foreach ($matches as $match) {
                $key = (string) $match[1][0];
                $offset = $match[1][1];
                $namespace = $match[2][0] ?? null;
                $place = $file . ':' . $this->line($content, $offset);

                if ($namespace === null) {
                    if (! Lang::has($key, 'ru', false)) {
                        $this->error($place, sprintf('Перевода %s в ядре нет. Свои тексты — в resources/lang/ru/%s.php, ключ %s::%s.имя', $key, $this->key, $this->key, $this->key));
                    }
                } elseif ($namespace === $this->key) {
                    if ($main === null || ! Arr::has($locales[$main], Str::after($key, '::'))) {
                        $this->error($place, sprintf('Нет перевода %s, на странице выведется сам ключ. Добавьте его в resources/lang/%s/%s.php', $key, $main ?? 'ru', Str::before(Str::after($key, '::'), '.')));
                    }
                } elseif (Str::snake(Str::studly($namespace)) === $this->key) {
                    $this->error($place, sprintf('Переводы модуля адресуются через %s::, а не %s::', $this->key, $namespace));
                }
            }
        }

        foreach (Arr::except($locales, [(string) $main]) as $locale => $groups) {
            $missing = array_diff(array_keys($this->translationKeys($locales[$main])), array_keys($this->translationKeys($groups)));

            if ($missing) {
                $this->warning('resources/lang/' . $locale, 'Не хватает переводов: ' . implode(', ', $missing));
            }
        }
    }

    /**
     * Ключи через точку; список строк — одно значение
     *
     * @return array<string, true>
     */
    private function translationKeys(array $lines, string $prefix = ''): array
    {
        $keys = [];

        foreach ($lines as $key => $value) {
            if (is_array($value) && $value !== [] && ! array_is_list($value)) {
                $keys += $this->translationKeys($value, $prefix . $key . '.');
            } else {
                $keys[$prefix . $key] = true;
            }
        }

        return $keys;
    }

    /**
     * Миграции
     */
    private function checkMigrations(): void
    {
        foreach ($this->files(['database/migrations/*.php']) as $file => $content) {
            if (! preg_match('/^\d{4}_\d{2}_\d{2}_\d{6}_\w+$/', basename($file, '.php'))) {
                $this->error($file, 'Имя миграции — ГГГГ_ММ_ДД_ЧЧММСС_описание.php');
            }

            if (! preg_match('/return\s+new\s+class/', $content)) {
                $this->error($file, 'Миграция возвращает анонимный класс: return new class extends Migration { ... };');
            }

            if (! preg_match('/function\s+down\s*\(/', $content)) {
                $this->warning($file, 'Нет down(): после удаления модуля его таблицы останутся в базе');
            }
        }
    }

    /**
     * module.php
     */
    private function checkConfig(): void
    {
        $file = 'module.php';

        if (! is_file($this->path . '/' . $file)) {
            $this->error($file, 'Файла нет, без него модуль не установится. Каркас создаёт php artisan make:module');

            return;
        }

        try {
            $config = include $this->path . '/' . $file;
        } catch (Throwable $e) {
            $this->error($file, 'Файл не подключается: ' . $e->getMessage());

            return;
        }

        if (! is_array($config)) {
            $this->error($file, 'Файл должен возвращать массив: return [...];');

            return;
        }

        // Эти ключи страница модуля в админке читает без проверки
        foreach (['name', 'description', 'version', 'author', 'homepage'] as $key) {
            if (! array_key_exists($key, $config)) {
                $this->error($file, 'Нет обязательного ключа ' . $key);
            } elseif ($config[$key] === '' && in_array($key, ['name', 'description'], true)) {
                $this->warning($file, 'Не заполнен ключ ' . $key);
            }
        }

        if (isset($config['version']) && (! is_string($config['version']) || ! preg_match('/^\d+\.\d+\.\d+$/', $config['version']))) {
            $this->error($file, 'version — три числа через точку, например 1.0.0');
        }

        if (empty($config['requires']) || ! is_string($config['requires'])) {
            $this->warning($file, 'Нет requires — минимальной версии Rotor строкой, сейчас ' . ROTOR_VERSION);
        } elseif (version_compare(ROTOR_VERSION, $config['requires'], '<')) {
            $this->error($file, sprintf('requires %s новее установленного Rotor %s, модуль не включится', $config['requires'], ROTOR_VERSION));
        }

        foreach (array_keys($config['models'] ?? []) as $model) {
            $this->checkModel($file, (string) $model);
        }
    }

    /**
     * Модель из секции models
     */
    private function checkModel(string $file, string $model): void
    {
        if (! is_subclass_of($model, Model::class)) {
            $this->error($file, sprintf('Модели %s нет. Класс указывается полностью или через use в начале файла', $model));

            return;
        }

        $morphName = property_exists($model, 'morphName') ? $model::$morphName : null;

        if (! is_string($morphName) || $morphName === '') {
            $this->error($file, sprintf('В модели %s нет public static string $morphName — имени типа записи', $model));
        } elseif (strlen($morphName) > self::MORPH_NAME_LENGTH) {
            $this->error($file, sprintf('$morphName «%s» длиннее %d символов и не поместится в колонку', $morphName, self::MORPH_NAME_LENGTH));
        }
    }

    /**
     * Готовит то, что маршруты вправе использовать: свой config и хелперы, в том же порядке, что и сайт
     */
    private function bootModule(): bool
    {
        foreach (['config.php', 'helpers.php', 'middleware.php'] as $file) {
            if (! is_file($this->path . '/' . $file)) {
                continue;
            }

            try {
                $result = include_once $this->path . '/' . $file;
            } catch (Throwable $e) {
                $this->error($file, 'Файл не подключается: ' . $e->getMessage());

                return false;
            }

            // У включённого модуля config уже загружен сайтом
            if ($file === 'config.php' && is_array($result) && config($this->key) === null) {
                config([$this->key => $result]);
            }
        }

        return true;
    }

    /**
     * Маршруты: обработчик существует, адрес свободен, закрытое закрыто
     */
    private function checkRoutes(): void
    {
        $file = 'routes.php';

        if (! is_file($this->path . '/' . $file)) {
            return;
        }

        try {
            $routes = $this->loadRoutes($this->path . '/' . $file);
        } catch (Throwable $e) {
            $this->error($file, 'Маршруты не загружаются: ' . $e->getMessage());

            return;
        }

        $aliases = $this->middlewareAliases();
        $taken = $this->takenRoutes();
        $named = [];

        foreach ($routes as $route) {
            // Имя с точкой на конце — префикс группы без своего имени у маршрута
            if ($route->getName() && ! str_ends_with((string) $route->getName(), '.')) {
                $named[$route->uri()] = true;
            }
        }

        foreach ($routes as $route) {
            // Route::redirect() и Route::view() обслуживает фреймворк, проверять в них нечего
            if (str_starts_with(ltrim($route->getActionName(), '\\'), 'Illuminate\\')) {
                continue;
            }

            $methods = array_values(array_diff($route->methods(), ['HEAD']));
            $place = $file . ' → ' . implode('|', $methods) . ' /' . ltrim($route->uri(), '/');

            try {
                // Собирает контроллер контейнером: его middleware объявлены в нём самом
                $middleware = array_filter($route->gatherMiddleware(), is_string(...));
            } catch (Throwable $e) {
                $this->error($place, 'Контроллер не создаётся: ' . $e->getMessage());

                continue;
            }

            $names = array_map(static fn (string $item): string => explode(':', $item)[0], $middleware);
            $api = in_array('api', $names, true);

            foreach ($names as $name) {
                if (! isset($aliases[$name]) && ! class_exists($name)) {
                    $this->error($place, sprintf('Middleware %s нет.%s', $name, $this->suggest($name, array_keys($aliases))));
                }
            }

            if (! $api && ! in_array('web', $names, true)) {
                $this->warning($place, 'Нет группы web (или api): без неё не работают сессия, вход и защита форм. Так бывает нужно только вебхукам');
            }

            foreach ($methods as $method) {
                if ($owner = $taken[$method . ' ' . $route->uri()] ?? null) {
                    $this->error($place, 'Адрес уже занят: ' . $owner);

                    break;
                }
            }

            $guarded = (bool) array_filter($names, static fn (string $name): bool => in_array($name, ['auth', 'check.user', 'check.admin', 'check.token'], true) || class_exists($name));

            if (preg_match('#^(api/)?admin(/|$)#', $route->uri()) && ! in_array('check.admin', $names, true)) {
                $this->error($place, 'Адрес админки открыт всем. Добавьте middleware check.admin, для владельца — check.admin:boss');
            }

            if ($methods === ['GET'] && preg_match('#(^|/)(delete|destroy|remove)(/|$)#', $route->uri())) {
                $this->warning($place, 'Удаление по ссылке: его можно вызвать с чужого сайта. Нужен DELETE или POST из формы с @csrf');
            }

            if (! $this->checkAction($place, $route, $guarded)) {
                continue;
            }

            if (! $api && ! isset($named[$route->uri()]) && ! str_starts_with($route->uri(), 'ajax/')) {
                $this->warning($place, 'У адреса нет имени — добавьте ->name(), чтобы ссылаться через route()');
            }
        }
    }

    /**
     * Обработчик маршрута; false — проверять дальше нечего
     */
    private function checkAction(string $place, RoutingRoute $route, bool $guarded): bool
    {
        $uses = $route->getAction('uses');

        if (! is_string($uses) || ! str_contains($uses, '@')) {
            return false;
        }

        [$class, $method] = explode('@', $uses, 2);

        try {
            if (! class_exists($class)) {
                $this->error($place, sprintf('Контроллера %s нет', $class));

                return false;
            }

            if (! method_exists($class, $method)) {
                $this->error($place, sprintf('В контроллере %s нет метода %s()', $class, $method));

                return false;
            }

            foreach ($route->signatureParameters() as $parameter) {
                if (! $guarded && ! $parameter->allowsNull() && $parameter->getAttributes(Authenticated::class, ReflectionAttribute::IS_INSTANCEOF)) {
                    $this->error($place, sprintf('Гость получит ошибку 500: #[CurrentUser] $%s для него null. Закройте маршрут check.user (в API — check.token) или примите ?User', $parameter->getName()));
                }
            }
        } catch (Throwable $e) {
            $this->error($place, 'Контроллер не загружается: ' . $e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Маршруты модуля отдельно от маршрутов сайта: модуль может быть выключен
     *
     * @return list<RoutingRoute>
     */
    private function loadRoutes(string $file): array
    {
        $router = new Router(app('events'), app());

        Route::swap($router);

        try {
            (static function (Router $router, string $file): void {
                include $file;
            })($router, $file);
        } finally {
            Route::swap($this->router);
        }

        return array_values($router->getRoutes()->getRoutes());
    }

    /**
     * Псевдонимы и группы middleware ядра, включённых модулей и самого модуля
     *
     * @return array<string, mixed>
     */
    private function middlewareAliases(): array
    {
        // Псевдонимы из bootstrap/app.php попадают в роутер, только когда создано HTTP-ядро
        app(HttpKernel::class);

        $file = $this->path . '/middleware.php';
        $own = is_file($file) ? include $file : [];

        return $this->router->getMiddleware() + $this->router->getMiddlewareGroups() + ($own['aliases'] ?? []);
    }

    /**
     * Адреса ядра и других модулей: «метод адрес» => обработчик
     *
     * @return array<string, string>
     */
    private function takenRoutes(): array
    {
        $taken = [];

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            $action = ltrim($route->getActionName(), '\\');

            // У редиректа и замыкания владельца не узнать: это может быть сам проверяемый модуль
            if (str_starts_with($action, 'Modules\\' . $this->name . '\\') || ! preg_match('/^(App|Modules)\\\\/', $action)) {
                continue;
            }

            foreach ($route->methods() as $method) {
                $taken[$method . ' ' . $route->uri()] = $action;
            }
        }

        return $taken;
    }

    /**
     * Остальные файлы
     */
    private function checkExtraFiles(): void
    {
        $spec = $this->path . '/openapi.json';

        if (is_file($spec) && ! json_validate((string) file_get_contents($spec))) {
            $this->error('openapi.json', 'Файл не читается как JSON');
        }

        if (! is_file($this->path . '/changelog.md')) {
            $this->warning('changelog.md', 'Нет истории версий: раздел «## 1.0.0» и список изменений');
        }
    }

    /**
     * Файлы модуля: путь от его корня => содержимое
     *
     * @param list<string> $names  имена или пути с *
     * @param list<string> $except каталоги, которые не нужны
     *
     * @return iterable<string, string>
     */
    private function files(array $names = ['*.php'], array $except = []): iterable
    {
        $finder = Finder::create()->files()->in($this->path)->followLinks()->sortByName()
            ->exclude(['vendor', 'node_modules', 'resources/assets', ...$except]);

        foreach ($names as $name) {
            str_contains($name, '/') ? $finder->path(dirname($name))->name(basename($name)) : $finder->name($name);
        }

        foreach ($finder as $file) {
            yield str_replace('\\', '/', $file->getRelativePathname()) => $file->getContents();
        }
    }

    /**
     * Подсказка с похожим именем
     *
     * @param list<string> $names
     */
    private function suggest(string $name, array $names): string
    {
        $best = null;
        $distance = max(3, intdiv(strlen($name), 2));

        foreach ($names as $candidate) {
            $current = levenshtein(strtolower($name), strtolower($candidate));

            if ($current < $distance) {
                [$best, $distance] = [$candidate, $current];
            }
        }

        return $best === null ? '' : ' Возможно, ' . $best;
    }

    private function line(string $content, int $offset): int
    {
        return substr_count($content, "\n", 0, $offset) + 1;
    }

    private function error(string $place, string $message): void
    {
        $this->add(true, $place, $message);
    }

    private function warning(string $place, string $message): void
    {
        $this->add(false, $place, $message);
    }

    private function add(bool $error, string $place, string $message): void
    {
        $this->issues[] = compact('error', 'place', 'message');
    }
}
