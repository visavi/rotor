<?php

namespace Tests\Feature\Console;

use App\Models\User;
use App\Services\ModuleCheckService;
use App\Support\Registry;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ModuleCheckTest extends TestCase
{
    /**
     * Имя фикстуры выбрано так, чтобы не пересечься с реальным модулем
     */
    private const string MODULE = 'CheckModuleFixture';

    private const string KEY = 'check_module_fixture';

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = base_path('modules/' . self::MODULE . '/');
    }

    protected function tearDown(): void
    {
        foreach ([self::MODULE, self::MODULE . 'Morph', self::MODULE . 'Guest', self::MODULE . 'Broken', self::MODULE . 'Helper'] as $module) {
            File::deleteDirectory(base_path('modules/' . $module));
        }

        parent::tearDown();
    }

    public function testGeneratedModuleHasNoErrors(): void
    {
        $this->artisan('make:module', [
            'name'         => self::MODULE,
            '--model'      => 'Task',
            '--admin'      => true,
            '--api'        => true,
            '--helpers'    => true,
            '--config'     => true,
            '--middleware' => true,
        ])->assertSuccessful();

        // Описание каркас оставляет пустым — его заполняет автор
        $this->assertSame(['Не заполнен ключ description'], array_column($this->check(), 'message'));
        $this->artisan('module:check', ['name' => self::MODULE])->assertSuccessful();
    }

    /**
     * Пример из инструкции копируют целиком: он обязан проходить собственную проверку
     */
    public function testGuideExampleHasNoIssues(): void
    {
        $guide = File::get(resource_path('ai/modules.md'));

        preg_match_all('/^`modules\/Notes\/([^`]+)`\n\n```\w+\n(.*?)^```$/ms', $guide, $files, PREG_SET_ORDER);
        $this->assertCount(12, $files);

        foreach ($files as [, $path, $content]) {
            // Своё имя и адреса: модуль Notes может быть установлен на самом деле
            $content = strtr($content, [
                'Modules\Notes'   => 'Modules\\' . self::MODULE,
                'notes::notes.'   => self::KEY . '::notes.',
                "'notes::"        => "'" . self::KEY . '::',
                "prefix('notes')" => "prefix('check-module-fixture')",
            ]);

            File::ensureDirectoryExists(dirname($this->path . $path));
            File::put($this->path . $path, $content);
        }

        $this->assertSame([], $this->check());
    }

    /**
     * Всё, что инструкция называет готовым, есть в ядре: после переименования её нужно поправить
     */
    public function testGuideMentionsExistingCode(): void
    {
        $guide = File::get(resource_path('ai/modules.md'));

        $classes = $this->mentions('/\b(App(?:\\\\\w+)+)/', $guide);
        $this->assertContains('App\Rules\TextLengthRule', $classes);

        foreach ($classes as $class) {
            $this->assertTrue(class_exists($class) || trait_exists($class), 'В инструкции класс, которого нет: ' . $class);
        }

        $methods = $this->mentions('/\$user->(\w+)\(/', $guide);
        $this->assertContains('chargeMoney', $methods);

        foreach ($methods as $method) {
            $this->assertTrue(method_exists(User::class, $method), 'В инструкции метод User, которого нет: ' . $method);
        }

        $registry = $this->mentions('/`(\w+)`/', str($guide)->betweenFirst('подключает поведение:', '. ')->value());
        $this->assertContains('onDeleteUser', $registry);

        foreach ($registry as $method) {
            $this->assertTrue(method_exists(Registry::class, $method), 'В инструкции метод Registry, которого нет: ' . $method);
        }

        // Функции из таблицы: имя в начале `кода`, не метод и не класс
        $table = str($guide)->betweenFirst('## Что брать из ядра', '## ')->value();
        $functions = $this->mentions('/`([a-z]\w*)\(/', $table);
        $this->assertContains('dateFixed', $functions);

        foreach ($functions as $function) {
            $this->assertTrue(function_exists($function), 'В инструкции функция, которой нет: ' . $function);
        }

        $this->app->make(HttpKernel::class);
        $middleware = $this->mentions('/\b(check\.\w+)/', $guide);
        $this->assertContains('check.user', $middleware);

        foreach ($middleware as $alias) {
            $this->assertArrayHasKey($alias, app('router')->getMiddleware(), 'В инструкции middleware, которого нет');
        }

        $commands = $this->mentions('/php artisan ([\w:]+)/', $guide);
        $this->assertContains('module:check', $commands);

        foreach ($commands as $command) {
            $this->assertArrayHasKey($command, Artisan::all(), 'В инструкции команда, которой нет');
        }
    }

    public function testGuideMentionsExistingHooks(): void
    {
        $guide = File::get(resource_path('ai/modules.md'));

        $table = str($guide)->betweenFirst('## Частые точки подключения', '`Registry`');
        preg_match_all('/`(\w+)`(?=[^|]*\|[^|]+\|$)/m', $table, $hooks);
        $this->assertNotEmpty($hooks[1]);

        $lines = array_map(static fn (string $hook): string => "Hook::add('{$hook}', static fn () => null);", $hooks[1]);

        $this->artisan('make:module', ['name' => self::MODULE])->assertSuccessful();
        File::put($this->path . 'hooks.php', "<?php\n\nuse App\\Support\\Hook;\n\n" . implode("\n", $lines) . "\n");

        $this->assertSame(['Не заполнен ключ description'], array_column($this->check(), 'message'));
    }

    #[DataProvider('mistakeProvider')]
    public function testFindsMistake(string $file, string $search, string $replace, string $message, bool $error = true): void
    {
        $this->artisan('make:module', ['name' => self::MODULE, '--model' => 'Task', '--admin' => true])->assertSuccessful();

        $content = File::get($this->path . $file);
        $this->assertStringContainsString($search, $content);
        File::put($this->path . $file, str_replace($search, $replace, $content));

        $found = array_filter($this->check(), static fn (array $issue): bool => str_contains($issue['message'], $message));

        $this->assertNotEmpty($found, 'Не найдено: ' . $message);
        $this->assertSame($error, reset($found)['error']);

        if ($error) {
            $this->artisan('module:check', ['name' => self::MODULE])->assertFailed();
        }
    }

    public static function mistakeProvider(): array
    {
        $controller = 'Http/Controllers/' . self::MODULE . 'Controller.php';
        $view = 'resources/views/index.blade.php';
        $settings = 'resources/views/admin/settings/_' . self::KEY . '.blade.php';
        $use = "use App\Http\Controllers\Controller;";
        $return = "return view('" . self::KEY . "::index');";

        return [
            'синтаксис'                  => [$controller, $return, 'return view(', 'Синтаксическая ошибка'],
            'незакрытый @if'             => [$view, '<div class="container">', '<div class="container">@if (true)', 'Синтаксическая ошибка в шаблоне'],
            'выдуманный класс'           => [$controller, $use, $use . "\nuse App\Services\MagicService;", 'Класса App\Services\MagicService нет'],
            'чужой namespace'            => [$controller, 'namespace Modules\\' . self::MODULE, 'namespace App', 'не найдётся автозагрузкой'],
            'нет шаблона'                => [$controller, '::index', '::list', 'Шаблона ' . self::KEY . '::list нет'],
            'шаблон через дефис'         => [$controller, self::KEY . '::index', 'check-module-fixture::index', 'адресуются через ' . self::KEY . '::'],
            'все поля запроса'           => [$controller, $return, "Task::query()->create(\$request->all());\n        " . $return, '$request->validated()'],
            'устаревшая функция'         => [$controller, $return, "getUser();\n        " . $return, 'getUser() устарела', false],
            'переменная в SQL'           => [$controller, $return, "DB::select(\"select * from users where id = \$id\");\n        " . $return, 'В SQL подставлена переменная', false],
            'форма без @csrf'            => [$settings, '@csrf', '', 'нет @csrf'],
            'форма в одинарных кавычках' => [$settings, "method=\"post\" action=\"{{ route('check-module-fixture.settings.update') }}\">\n        @csrf", "method='post'>", 'нет @csrf'],
            'вывод без экранирования'    => [$view, '<div class="container">', '<div class="container">{!! $task->title !!}', 'Вывод без экранирования', false],
            'нет перевода'               => [$view, self::KEY . '.title', self::KEY . '.missing', 'Нет перевода'],
            'языки расходятся'           => ['resources/lang/en/' . self::KEY . '.php', "'title'", "'other'", 'Не хватает переводов: ' . self::KEY . '.title', false],
            'выдуманный хук'             => ['hooks.php', "'sidebarMenu'", "'sidebarMenus'", 'Возможно, sidebarMenu', false],
            'выдуманный Registry'        => ['hooks.php', 'use App\Support\Hook;', "use App\Support\Hook;\nuse App\Support\Registry;\n\nRegistry::onUserDelete(fn () => null);", 'Метода Registry::onUserDelete() нет'],
            'нет метода'                 => ['routes.php', "'index'])", "'list'])", 'нет метода list()'],
            'выдуманный middleware'      => ['routes.php', "middleware('web')", "middleware(['web', 'check.users'])", 'Возможно, check.user'],
            'открытая админка'           => ['routes.php', "get('/check-module-fixture'", "get('/admin/check-module-fixture'", 'Адрес админки открыт всем'],
            'занятый адрес'              => ['routes.php', "get('/check-module-fixture'", "get('/users'", 'Адрес уже занят'],
            'удаление через GET'         => ['routes.php', "get('/check-module-fixture'", "get('/check-module-fixture/delete'", 'Удаление по ссылке', false],
            'будущая версия'             => ['module.php', ROTOR_VERSION, '99.0.0', 'новее установленного Rotor'],
        ];
    }

    public function testLongMorphNameIsAnError(): void
    {
        // Своё имя модуля: загруженный класс прошлой фикстуры PHP не перечитает
        $module = self::MODULE . 'Morph';
        $this->artisan('make:module', ['name' => $module, '--model' => 'Task'])->assertSuccessful();

        $file = base_path('modules/' . $module . '/Models/Task.php');
        File::put($file, str_replace("morphName = 'tasks'", "morphName = 'check_module_fixture_tasks'", File::get($file)));

        $this->assertStringContainsString('длиннее 20 символов', $this->messages($module));
    }

    public function testCurrentUserOnOpenRouteIsAnError(): void
    {
        $module = self::MODULE . 'Guest';
        $this->artisan('make:module', ['name' => $module])->assertSuccessful();

        $file = base_path('modules/' . $module . '/Http/Controllers/' . $module . 'Controller.php');
        File::put($file, str_replace('index()', 'index(#[\Illuminate\Container\Attributes\CurrentUser] \App\Models\User $user)', File::get($file)));

        $this->assertStringContainsString('Гость получит ошибку 500', $this->messages($module));
    }

    /**
     * Битый файл модуля — замечание с его именем, а не падение самой проверки
     */
    public function testBrokenFilesAreReported(): void
    {
        $module = self::MODULE . 'Broken';
        $base = base_path('modules/' . $module . '/');
        $lang = 'resources/lang/en/check_module_fixture_broken.php';

        $this->artisan('make:module', ['name' => $module])->assertSuccessful();

        // Первым: загруженный класс контроллера PHP уже не перечитает
        $controller = $base . 'Http/Controllers/' . $module . 'Controller.php';
        File::put($controller, str_replace('    /**', "    public function __construct(private \\Countable \$items)\n    {\n    }\n\n    /**", File::get($controller)));
        $this->assertStringContainsString('Контроллер не создаётся', $this->messages($module));

        File::put($base . 'middleware.php', '<?php return missingFunction();');
        $this->assertStringContainsString('missingFunction()', $this->messages($module));
        File::delete($base . 'middleware.php');

        $config = File::get($base . 'module.php');
        File::put($base . 'module.php', str_replace("'1.0.0'", "['1']", $config));
        $this->assertStringContainsString('три числа через точку', $this->messages($module));
        File::put($base . 'module.php', $config);

        File::put($base . $lang, '<?php return missingFunction();');
        $this->assertStringContainsString('Файл не подключается', $this->messages($module));
    }

    public function testRoutesMayUseOwnConfigAndHelpers(): void
    {
        $module = self::MODULE . 'Helper';
        $base = base_path('modules/' . $module . '/');

        $this->artisan('make:module', ['name' => $module])->assertSuccessful();
        File::put($base . 'config.php', "<?php\n\nreturn ['slug' => 'fixture'];\n");
        File::put($base . 'helpers.php', "<?php\n\nfunction checkModuleFixtureSlug(): string\n{\n    return config('check_module_fixture_helper.slug') . '-page';\n}\n");
        File::put($base . 'routes.php', str_replace("'/check-module-fixture-helper'", 'checkModuleFixtureSlug()', File::get($base . 'routes.php')));

        $this->assertSame('Не заполнен ключ description', $this->messages($module));
    }

    public function testUnknownModuleFails(): void
    {
        $this->artisan('module:check', ['name' => 'NoSuchModuleFixture'])->assertFailed();
        $this->artisan('module:check', ['name' => '../app'])->assertFailed();
    }

    public function testSiteRoutesSurviveCheck(): void
    {
        $this->artisan('make:module', ['name' => self::MODULE])->assertSuccessful();
        $this->check();

        $this->assertNotEmpty(route('home'));
        $this->assertFalse(app('router')->has('check-module-fixture.index'));
    }

    /**
     * @return list<array{error: bool, place: string, message: string}>
     */
    private function check(): array
    {
        return app(ModuleCheckService::class)->check(self::MODULE);
    }

    /**
     * @return list<string>
     */
    private function mentions(string $pattern, string $text): array
    {
        preg_match_all($pattern, $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    private function messages(string $module): string
    {
        return implode("\n", array_column(app(ModuleCheckService::class)->check($module), 'message'));
    }
}
