# Как написать модуль для Rotor

Инструкция для ИИ-помощника и для человека. Rotor — модульная CMS на Laravel 13, PHP 8.3+.
Всё новое на сайте делается модулем: каталог `modules/<Имя>/` со своими маршрутами, моделями, шаблонами и переводами.

## Главные правила

1. **Не менять ядро.** Каталоги `app/`, `resources/views/`, `routes/`, `database/`, `vendor/` перезаписывает обновление. Пишите только в `modules/<Имя>/`.
2. **Не выдумывать API.** Используйте классы, хуки и функции из этой инструкции или найденные в коде ядра. Не уверены, что метод есть, — откройте файл и проверьте; нет доступа к файлам — спросите человека.
3. **Начинать с каркаса**, а не с пустого каталога, и не копировать соседний модуль.
4. **В конце проверить**: `php artisan module:check <Имя>`. Исправляйте, пока не останется ошибок.

## Порядок работы

```bash
php artisan make:module Notes --model=Note   # каркас; --admin — страница настроек, --api — методы API
# ... дописать код ...
php artisan module:check Notes               # проверка, печатает файл, строку и что исправить
```

Затем владелец сайта включает модуль в админке: «Панель → Модули → Установить». Включение выполняет миграции модуля; обычный `php artisan migrate` их не видит.

У включённого модуля список файлов хранится в кеше: после добавления `hooks.php`, `helpers.php`, `routes.php` или команды выполните `php artisan module:sync`, после новой миграции — `php artisan module:migrate`.

**Нет консоли** (обычный хостинг, чат без доступа к файлам): выдайте все файлы целиком, каждый с путём от корня сайта, без сокращений «остальное без изменений». За основу возьмите пример ниже. Человек загрузит каталог в `modules/` и включит модуль в админке. Пробовать новый модуль лучше на копии сайта, а перед включением сделать резервную копию базы.

## Имена

Для модуля `MyNotes`:

| Что | Вид | Пример |
|---|---|---|
| Каталог и пространство имён | StudlyCase | `modules/MyNotes`, `Modules\MyNotes\...` |
| Шаблоны, переводы, `config()` | snake_case | `my_notes::index`, `__('my_notes::my_notes.title')` |
| Адреса и имена маршрутов | kebab-case | `/my-notes`, `my-notes.index` |
| Файлы из `resources/assets` | слитно, во множественном числе | `/assets/modules/mynotes/app.js` |

Путь к классу повторяет пространство имён с учётом регистра: `Modules\MyNotes\Models\Note` → `modules/MyNotes/Models/Note.php`. Шаблон `my_notes::index` → `modules/MyNotes/resources/views/index.blade.php`.

## Файлы модуля

| Файл | Зачем |
|---|---|
| `module.php` | Название, версия, `requires` — минимальная версия Rotor, модели, ссылки в админке. Обязателен |
| `routes.php` | Маршруты сайта, админки и API |
| `hooks.php` | Пункты меню и свои блоки в шаблонах ядра |
| `Http/Controllers/`, `Http/Requests/`, `Models/` | Код |
| `database/migrations/` | Таблицы и настройки модуля |
| `resources/views/`, `resources/lang/{ru,en,ua}/` | Шаблоны и переводы |
| `changelog.md` | История версий |

## Полный пример: личные заметки

Рабочий модуль: список своих заметок, добавление и удаление.

`modules/Notes/module.php`

```php
<?php

use Modules\Notes\Models\Note;

return [
    'name'        => 'Заметки',
    'description' => 'Личные заметки пользователя',
    'version'     => '1.0.0',
    'requires'    => '14.12.0',
    'author'      => 'Автор',
    'email'       => 'author@example.com',
    'homepage'    => 'https://example.com',

    'models' => [
        Note::class => [
            'label' => 'notes::notes.title',
        ],
    ],
];
```

`modules/Notes/routes.php`

```php
<?php

use Illuminate\Support\Facades\Route;
use Modules\Notes\Http\Controllers\NoteController;

Route::middleware(['web', 'check.user'])
    ->controller(NoteController::class)
    ->prefix('notes')
    ->name('notes.')
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::delete('/{id}', 'destroy')->whereNumber('id')->name('destroy');
    });
```

`modules/Notes/hooks.php`

```php
<?php

use App\Models\User;
use App\Support\Hook;
use App\Support\Registry;
use Modules\Notes\Models\Note;

// Ссылка в боковом меню — только авторизованным
Hook::add('sidebarMenu', static function (): ?string {
    if (auth()->guest()) {
        return null;
    }

    return '<li>
        <a class="menu-item' . (request()->is('notes*') ? ' active' : '') . '" href="' . route('notes.index') . '">
            <i class="menu-icon fas fa-sticky-note"></i>
            <span class="menu-label">' . __('notes::notes.title') . '</span>
        </a>
    </li>';
});

// Вместе с пользователем удаляются его записи
Registry::onDeleteUser(static function (User $user): void {
    Note::query()->where('user_id', $user->id)->delete();
});
```

`modules/Notes/Models/Note.php`

```php
<?php

declare(strict_types=1);

namespace Modules\Notes\Models;

use App\Casts\TextCast;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int             $id
 * @property int             $user_id
 * @property string          $title
 * @property string          $text
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
class Note extends Model
{
    /**
     * Имя типа записи в базе: до 20 символов, после релиза не менять
     */
    public static string $morphName = 'notes';

    protected $fillable = ['user_id', 'title', 'text'];

    protected function casts(): array
    {
        return [
            'user_id' => 'int',
            'title'   => TextCast::class,
            'text'    => TextCast::class,
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withDefault();
    }
}
```

`modules/Notes/Http/Requests/NoteRequest.php`

```php
<?php

declare(strict_types=1);

namespace Modules\Notes\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class NoteRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'min:3', 'max:100'],
            'text'  => ['required', 'string', 'max:5000'],
        ];
    }
}
```

`modules/Notes/Http/Controllers/NoteController.php`

```php
<?php

declare(strict_types=1);

namespace Modules\Notes\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use Modules\Notes\Http\Requests\NoteRequest;
use Modules\Notes\Models\Note;

class NoteController extends Controller
{
    /**
     * Список своих заметок
     */
    public function index(#[CurrentUser] User $user): View
    {
        $notes = Note::query()
            ->where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(10);

        return view('notes::index', compact('notes'));
    }

    /**
     * Добавление
     */
    public function store(NoteRequest $request, #[CurrentUser] User $user): RedirectResponse
    {
        Note::query()->create([...$request->validated(), 'user_id' => $user->id]);

        return redirect()->route('notes.index')
            ->with('success', __('main.record_saved_success'));
    }

    /**
     * Удаление: чужая заметка не найдётся и вернёт 404
     */
    public function destroy(int $id, #[CurrentUser] User $user): RedirectResponse
    {
        Note::query()->where('user_id', $user->id)->findOrFail($id)->delete();

        return redirect()->route('notes.index')
            ->with('success', __('main.record_deleted_success'));
    }
}
```

`modules/Notes/database/migrations/2026_01_01_000000_create_notes_table.php`

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('notes')) {
            Schema::create('notes', function (Blueprint $table) {
                $table->increments('id');
                $table->integer('user_id');
                $table->string('title', 100);
                $table->text('text');
                $table->dateTime('created_at');
                $table->dateTime('updated_at');

                $table->index(['user_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('notes');
    }
};
```

`modules/Notes/resources/views/index.blade.php`

```blade
@extends('layout')

@section('title', __('notes::notes.title'))

@section('breadcrumb')
    <nav>
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="/"><i class="fas fa-home"></i></a></li>
            <li class="breadcrumb-item active">{{ __('notes::notes.title') }}</li>
        </ol>
    </nav>
@stop

@section('content')
    @forelse ($notes as $note)
        <div class="section mb-3 shadow">
            <div class="section-title">{{ $note->title }}</div>
            <div class="section-body text-break">{!! nl2br(e($note->text)) !!}</div>
            <small class="text-muted">{{ dateFixed($note->created_at) }}</small>

            <form action="{{ route('notes.destroy', ['id' => $note->id]) }}" method="post" data-confirm="{{ __('notes::notes.confirm_delete') }}">
                @csrf
                @method('DELETE')
                <button class="btn btn-sm btn-danger">{{ __('main.delete') }}</button>
            </form>
        </div>
    @empty
        {{ showError(__('main.empty_records')) }}
    @endforelse

    {{ $notes->links() }}

    <div class="section-form mb-3 shadow">
        <form action="{{ route('notes.store') }}" method="post">
            @csrf
            <div class="mb-3{{ hasError('title') }}">
                <label for="title" class="form-label">{{ __('main.title') }}:</label>
                <input class="form-control" id="title" name="title" maxlength="100" value="{{ old('title') }}" required>
                <div class="invalid-feedback">{{ textError('title') }}</div>
            </div>

            <div class="mb-3{{ hasError('text') }}">
                <label for="text" class="form-label">{{ __('main.text') }}:</label>
                <textarea class="form-control" id="text" name="text" rows="5" maxlength="5000" required>{{ old('text') }}</textarea>
                <div class="invalid-feedback">{{ textError('text') }}</div>
            </div>

            <button class="btn btn-primary">{{ __('main.save') }}</button>
        </form>
    </div>
@stop
```

`modules/Notes/resources/lang/ru/notes.php`

```php
<?php

return [
    'title'          => 'Заметки',
    'confirm_delete' => 'Удалить заметку?',
];
```

`modules/Notes/resources/lang/en/notes.php`

```php
<?php

return [
    'title'          => 'Notes',
    'confirm_delete' => 'Delete this note?',
];
```

`modules/Notes/resources/lang/ua/notes.php`

```php
<?php

return [
    'title'          => 'Нотатки',
    'confirm_delete' => 'Видалити нотатку?',
];
```

`modules/Notes/changelog.md`

```markdown
# Changelog

## 1.0.0
- Первый релиз
```

## Безопасность — обязательно

- **Права на маршруте.** Действия пользователя — `check.user`. Админка — `check.admin:<уровень>` (`boss`, `admin`, `moder`, `editor`) и адрес с `/admin`. API — группа `api` и `check.token`.
- **Только своё.** Личные записи выбираются с `->where('user_id', $user->id)`, а не одним `find($id)`.
- **Изменения — не через GET.** Добавление, правка и удаление — POST, PUT, PATCH или DELETE, в каждой форме `@csrf`.
- **Вывод — `{{ }}`.** `{!! !!}` допустим только для уже очищенного HTML. Для текста из редактора: каст `HtmlCast` в модели и `renderHtml($text)` в шаблоне.
- **Ввод — через `FormRequest`** и `$request->validated()`. Никогда `create($request->all())`, `$_GET`, `$_POST`.
- **SQL — построителем запросов.** Не подставлять переменные в `DB::raw`, `whereRaw`, `DB::select`: параметры — через `?`.

## Что брать из ядра

| Нужно | Готовое |
|---|---|
| Текущий пользователь | `#[CurrentUser] User $user` в экшене, `auth()->user()` в остальных местах; `?User`, если страница открыта гостям |
| Настройка сайта | `setting('имя')` |
| Дата в шаблоне | `dateFixed($date)` |
| Ошибка поля формы | `hasError('поле')` и `textError('поле')`, см. пример |
| Сообщение после действия | `redirect()->with('success', '...')` или `->with('danger', '...')` |
| Редактор текста | `<textarea class="form-control tiptap">`, правило `new App\Rules\TextLengthRule(5, 5000)`, каст `App\Casts\HtmlCast` |
| Заголовок и короткий текст | каст `App\Casts\TextCast` |
| Списать деньги пользователя | `$user->chargeMoney($сумма)`, вернёт `false`, если не хватает |
| Отметка 18+ | колонка `adult` (`boolean`), трейт `App\Traits\AdultTrait`, в форме `@include('app/_adult_field', ['model' => $note])`, при сохранении `App\Services\AdultService::field($request, $note->adult)`; если `$note->isAdultHidden()`, вместо содержимого `@include('app/_adult')`, а на месте картинки — `@include('app/_adult', ['media' => true])` |
| Подтверждение действия | `data-confirm="Вопрос?"` на форме или кнопке |
| Свой скрипт | `@push('scripts')`, без `onclick="функция()"` |
| Оформление | классы Bootstrap 5, иконки Font Awesome |

## Частые точки подключения

`Hook::add('имя', callable)` вставляет HTML, `null` — ничего не выводить.

| Хук | Где |
|---|---|
| `sidebarMenu` | Боковое меню |
| `contentStart`, `contentEnd` | До и после содержимого страницы |
| `footerColumnMiddle` | Колонка подвала |
| `head`, `footer` | Перед `</head>` и `</body>` |
| `userProfileLinks`, `userPersonalEnd` | Анкета пользователя |
| `adminBlockModer`, `adminBlockAdmin`, `adminBlockBoss` | Плитки в панели |
| `adminSettingsNav` | Меню настроек, готовый пункт создаёт `--admin` |

`Registry` в `hooks.php` подключает поведение: `onDeleteUser`, `sitemap`, `complaint`, `onSettingsSave`. Поиск, лента, рейтинг и вложения включаются ключами `models` в `module.php`.

Полная документация: [модули](https://visavi.net/docs/rotor-modules), [хуки](https://visavi.net/docs/rotor-hooks), [интеграция с ядром](https://visavi.net/docs/rotor-module-integration).

## Частые ошибки

- `getUser()`, `setFlash()`, `getInput()` устарели — замена в таблице выше.
- Даты — колонки `dateTime` и `now()`, а не `integer` и `time()`.
- Колонки ядра строгие: у поля без значения нужен `default()` или `nullable()`.
- Текст на странице — через `__()`, ключ добавлен во все языки модуля.
- Настройки модуля добавляет миграция в таблицу `settings`; образец создаёт `make:module --admin`.
- В выпущенном модуле старую миграцию не править: изменение таблицы — новым файлом.
- Каждый выпуск — новая `version` в `module.php` и раздел в `changelog.md`.

## Перед сдачей

1. `php artisan module:check <Имя>` без ошибок.
2. Страницы открываются гостем, пользователем и администратором — каждому видно только положенное.
3. Чужую запись нельзя открыть, изменить или удалить, подставив её `id`.
