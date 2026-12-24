<?php

use App\Models\Ban;
use App\Models\Banhist;
use App\Models\BlackList;
use App\Models\Error;
use App\Models\Notice;
use App\Models\Online;
use App\Models\Setting;
use App\Models\Spam;
use App\Models\Sticker;
use App\Models\User;
use App\Services\CaptchaService;
use App\Services\CloudFlareService;
use App\Services\HtmlRenderer;
use App\Services\MailService;
use App\Support\Hook;
use App\Support\Locale;
use cbschuld\Browser;
use Illuminate\Container\Container;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use ReCaptcha\ReCaptcha;

const ROTOR_VERSION = '14.10.2';

/**
 * @deprecated Мост совместимости для модулей, не обновлённых на datetime. Будет удалён в 15.0
 */
define('SITETIME', time());

/**
 * Форматирует время с учетом часовых поясов
 *
 * int|string в $timestamp — мост совместимости для модулей с timestamp-полями, будет удалён в 15.0
 */
function dateFixed(
    DateTimeInterface|int|string|null $timestamp,
    string $format = 'd.m.Y / H:i',
    bool $original = false,
): string {
    if (is_numeric($timestamp)) {
        $timestamp = (int) $timestamp;
    }

    $date = Date::parse($timestamp)->setTimezone(config('app.timezone'));
    $shift = (int) auth()->user()?->timezone;
    $dateStamp = $date->addHours($shift)->format($format);

    if ($original) {
        return $dateStamp;
    }

    $today = Date::now()->addHours($shift)->format('d.m.Y');
    $yesterday = Date::now()->addHours($shift)->subDay()->format('d.m.Y');

    $replaces = [
        $today      => __('main.today'),
        $yesterday  => __('main.yesterday'),
        'January'   => __('main.january'),
        'February'  => __('main.february'),
        'March'     => __('main.march'),
        'April'     => __('main.april'),
        'May'       => __('main.may'),
        'June'      => __('main.june'),
        'July'      => __('main.july'),
        'August'    => __('main.august'),
        'September' => __('main.september'),
        'October'   => __('main.october'),
        'November'  => __('main.november'),
        'December'  => __('main.december'),
    ];

    return strtr($dateStamp, $replaces);
}

/**
 * Преобразует специальные символы в HTML-сущности
 *
 * @deprecated будет удалено в 15.0: экранировать e(), символы направления текста
 *             в имени и статусе вырезает модель User при сохранении
 *
 * @return ($string is array ? array : string)
 */
function check(array|string|null $string, bool $doubleEncode = true): array|string
{
    if (is_array($string)) {
        foreach ($string as $key => $val) {
            $string[$key] = check($val, $doubleEncode);
        }
    } else {
        $string = htmlspecialchars((string) $string, ENT_QUOTES, 'UTF-8', $doubleEncode);
        $search = [chr(0), "\x00", "\x1A", chr(226) . chr(128) . chr(174)];
        $string = str_replace($search, [], $string);
    }

    return $string;
}

/**
 * Преобразует в положительное число
 *
 * @deprecated будет удалено в 15.0: (int) или $request->integer() — abs() молча
 *             превращает минус в плюс
 */
function int(array|int|string|null $num): int
{
    return abs((int) $num);
}

/**
 * Преобразует все элементы массива в int
 *
 * @deprecated будет удалено в 15.0: array_map(intval(...), $request->array('del')) —
 *             массив, а не null, и '0' не теряется
 */
function intar(array|int|string|null $numbers): ?array
{
    if (! $numbers) {
        return null;
    }

    if (is_array($numbers)) {
        $numbers = array_map('intval', $numbers);
    } else {
        $numbers = [(int) $numbers];
    }

    return $numbers;
}

/**
 * Возвращает размер в человеко читаемом формате
 */
function formatSize(int $bytes, int $precision = 2): string
{
    $units = ['B', 'Kb', 'Mb', 'Gb', 'Tb'];
    $pow = floor(($bytes ? log($bytes) : 0) / log(1000));
    $pow = (int) min($pow, count($units) - 1);

    $bytes /= (1 << (10 * $pow));

    return round($bytes, $precision) . $units[$pow];
}

/**
 * Возвращает размер файла человеко-читаемом формате
 *
 * @deprecated будет удалено в 15.0: formatSize(filesize($file))
 */
function formatFileSize(string $file): string
{
    if (file_exists($file) && is_file($file)) {
        return formatSize((int) filesize($file));
    }

    return formatSize(0);
}

/**
 * Возвращает время в человеко-читаемом формате
 */
function formatTime(int $time, int $crumbs = 2): string
{
    if ($time < 1) {
        return '0';
    }

    $units = [
        __('main.plural_years')   => 31536000,
        __('main.plural_months')  => 2592000,
        __('main.plural_days')    => 86400,
        __('main.plural_hours')   => 3600,
        __('main.plural_minutes') => 60,
        __('main.plural_seconds') => 1,
    ];

    $return = [];

    foreach ($units as $unit => $seconds) {
        $format = (int) ($time / $seconds);
        $time %= $seconds;

        if ($format >= 1) {
            $return[] = plural($format, $unit);
        }
    }

    return implode(' ', array_slice($return, 0, $crumbs));
}

/**
 * Приводит текст к строке
 *
 * @deprecated 15.0 Фильтры модулей (антимат) применяются при выводе кастами
 *             HtmlCast и TextCast, вызывать хелпер не нужно
 */
function antimat(?string $str): string
{
    return (string) $str;
}

/**
 * Возвращает количество пользователей онлайн по типам
 */
function statsOnline(): array
{
    return Cache::remember('online', 60, static function () {
        $rows = Online::query()->select('user_id')->get();

        $users = $rows->whereNotNull('user_id')->unique('user_id');
        $usersCount = $users->count();
        $guestsCount = $rows->whereNull('user_id')->count();
        $total = $usersCount + $guestsCount;

        return [$usersCount, $guestsCount, $total, $users];
    });
}

/**
 * Возвращает количество пользователей онлайн
 */
function showOnline(): ?HtmlString
{
    if (setting('onlines')) {
        $online = statsOnline();

        return new HtmlString(view('app/_online', compact('online'))->render());
    }

    return null;
}

/**
 * Выводит счетчик посещений (наполняется модулями через хук counter)
 */
function showCounter(): ?HtmlString
{
    if (Hook::has('counter')) {
        return new HtmlString(Hook::call('counter'));
    }

    return null;
}

/**
 * Возвращает количество пользователей
 */
function statsUsers(): string
{
    return Cache::remember('statUsers', 1800, static function () {
        $stat = (string) User::query()->count();
        $new = User::query()->where('created_at', '>', now()->subDay())->count();

        if ($new) {
            $stat .= '/+' . $new;
        }

        return $stat;
    });
}

/**
 * Возвращает количество администраторов
 */
function statsAdmins(): int
{
    return Cache::remember('statAdmins', 3600, static function () {
        return User::query()->whereIn('level', User::ADMIN_GROUPS)->count();
    });
}

/**
 * Возвращает количество жалоб, один запрос на страницу
 */
function statsSpam(): int
{
    return once(static fn (): int => Spam::query()->count());
}

/**
 * Возвращает количество забанненых пользователей
 */
function statsBanned(): int
{
    return User::query()
        ->where('level', User::BANNED)
        ->where(static fn ($query) => $query->whereNull('timeban')->orWhere('timeban', '>', now()))
        ->count();
}

/**
 * Возвращает количество записей в истории банов
 */
function statsBanHist(): int
{
    return Banhist::query()->count();
}

/**
 * Возвращает количество ожидающих подтверждения регистрации
 */
function statsRegList(): int
{
    return User::query()->where('level', User::PENDED)->count();
}

/**
 * Возвращает количество забаненных по IP
 */
function statsIpBanned(): int
{
    return Ban::query()->count();
}

/**
 * Возвращает количество записей в черном списке
 */
function statsBlacklist(): string
{
    $blacklist = BlackList::query()
        ->selectRaw('type, count(*) as total')
        ->groupBy('type')
        ->pluck('total', 'type')
        ->all();

    $list = $blacklist + ['login' => 0, 'email' => 0, 'domain' => 0];

    return $list['login'] . '/' . $list['email'] . '/' . $list['domain'];
}

/**
 * Возвращает количество стикеров
 */
function statsStickers(): int
{
    return Sticker::query()->count();
}

/**
 * Частично скрывает email
 */
function hideMail(string $email): string
{
    return preg_replace('/(?<=.).(?=.*@)/u', '*', $email) ?? '';
}

/**
 * Возвращает иконку расширения
 */
function icons(string $ext): HtmlString
{
    $icons = [
        'php'  => 'fa-regular fa-file-code',
        'ppt'  => 'fa-regular fa-file-powerpoint',
        'doc'  => 'fa-regular fa-file-word',
        'docx' => 'fa-regular fa-file-word',
        'xls'  => 'fa-regular fa-file-excel',
        'xlsx' => 'fa-regular fa-file-excel',
        'txt'  => 'fa-regular fa-file-alt',
        'css'  => 'fa-regular fa-file-alt',
        'dat'  => 'fa-regular fa-file-alt',
        'html' => 'fa-regular fa-file-alt',
        'htm'  => 'fa-regular fa-file-alt',
        'wav'  => 'fa-regular fa-file-audio',
        'amr'  => 'fa-regular fa-file-audio',
        'mp3'  => 'fa-regular fa-file-audio',
        'mid'  => 'fa-regular fa-file-audio',
        'zip'  => 'fa-regular fa-file-archive',
        'rar'  => 'fa-regular fa-file-archive',
        '7z'   => 'fa-regular fa-file-archive',
        'gz'   => 'fa-regular fa-file-archive',
        '3gp'  => 'fa-regular fa-file-video',
        'mp4'  => 'fa-regular fa-file-video',
        'jpg'  => 'fa-regular fa-file-image',
        'jpeg' => 'fa-regular fa-file-image',
        'bmp'  => 'fa-regular fa-file-image',
        'wbmp' => 'fa-regular fa-file-image',
        'gif'  => 'fa-regular fa-file-image',
        'png'  => 'fa-regular fa-file-image',
        'webp' => 'fa-regular fa-file-image',
        'ttf'  => 'fa-solid fa-font',
        'pdf'  => 'fa-regular fa-file-pdf',
        'csv'  => 'fa-regular fa-file-csv',
    ];

    $ico = $icons[$ext] ?? 'fa-regular fa-file';

    return new HtmlString('<i class="' . $ico . '"></i>');
}

/**
 * Возвращает обрезанную строку с удалением перевода строки
 */
function truncateDescription(HtmlString|string|null $value, int $words = 20, string $end = ''): string
{
    // Описание попадает в meta: скрытое от гостей туда не идёт
    $value = HtmlRenderer::hidden((string) $value, '');
    $value = preg_replace('/<[^>]+>/', ' ', $value) ?? '';
    $value = html_entity_decode($value, ENT_QUOTES, 'UTF-8');
    $value = trim(preg_replace('/\s+/', ' ', $value) ?? '');

    return Str::words($value, $words, $end);
}

/**
 * Форматирует вывод числа: плюс зелёным, минус красным, цвета берутся из темы
 */
function formatNum(int|float $num): HtmlString
{
    if ($num > 0) {
        $data = '<span class="text-success">+' . $num . '</span>';
    } elseif ($num < 0) {
        $data = '<span class="text-danger">' . $num . '</span>';
    } else {
        $data = '<span>0</span>';
    }

    return new HtmlString($data);
}

/**
 * Форматирует вывод числа
 */
function formatShortNum(int $num): int|string
{
    $thresholds = [
        1_000_000_000_000 => 'T',
        1_000_000_000     => 'B',
        1_000_000         => 'M',
        1_000             => 'K',
    ];

    foreach ($thresholds as $threshold => $suffix) {
        if ($num > $threshold) {
            return round($num / $threshold, 1) . $suffix;
        }
    }

    return $num;
}

/**
 * Удаляет директорию рекурсивно
 *
 * @deprecated будет удалено в 15.0: File::deleteDirectory()
 */
function deleteDir(string $dir): void
{
    if (file_exists($dir)) {
        if ($files = glob($dir . '/*')) {
            foreach ($files as $file) {
                is_dir($file) ? deleteDir($file) : unlink($file);
            }
        }
        rmdir($dir);
    }
}

/**
 * Удаляет файл
 *
 * @deprecated будет удалено в 15.0: File::delete() — отсутствующий файл тоже не ошибка
 */
function deleteFile(string $path): bool
{
    if (file_exists($path) && is_file($path)) {
        unlink($path);
    }

    return true;
}

/**
 * Отправляет уведомление об упоминании в приват
 *
 * @param User|null $author Автор текста, по умолчанию вошедший пользователь
 */
function sendNotify(string $text, string $url, string $title, array $exclude = [], ?User $author = null): void
{
    if (! $login = ($author ?? auth()->user())?->login) {
        return;
    }

    $excludeLogins = array_merge([$login], $exclude);

    preg_match_all('/<a[^>]+class="user"[^>]*href="\/users\/([\w\-]+)"/', $text, $matches);

    if (! empty($matches[1])) {
        // Не больше десяти: одним комментарием с сотнями упоминаний рассылали спам от имени сайта
        $usersAnswer = array_slice(array_unique(array_diff($matches[1], $excludeLogins)), 0, 10);

        foreach ($usersAnswer as $user) {
            $user = getUserByLogin($user);

            if ($user?->notify_mention) {
                $notify = textNotice('notify', compact('login', 'url', 'title', 'text'));
                $user->sendMessage(null, $notify);
            }
        }
    }
}

/**
 * Возвращает приватное сообщение
 */
function textNotice(string $type, array $replace = []): string
{
    $message = Notice::query()->where('type', $type)->first();

    if (! $message) {
        return __('main.text_missing');
    }

    if (isset($replace['url'])) {
        $replace['page'] = '<a href="' . $replace['url'] . '">' . ($replace['title'] ?? $replace['url']) . '</a>';
        unset($replace['url'], $replace['title']);
    }

    foreach ($replace as $key => $val) {
        if ($key === 'login') {
            $val = '<a class="user" href="/users/' . $val . '">@' . $val . '</a>';
        }

        if ($key === 'text') {
            $message->text = str_replace('<p>%text%</p>', '%text%', $message->text);
        }

        $message->text = str_replace('%' . $key . '%', $val, $message->text);
    }

    return $message->text;
}

/**
 * Возвращает блок статистики производительности
 */
function performance(): ?HtmlString
{
    if (isAdmin() && setting('performance')) {
        $queries = getQueryLog();
        $timeQueries = array_sum(array_column($queries, 'time'));

        return new HtmlString(view('app/_performance', compact('queries', 'timeQueries'))->render());
    }

    return null;
}

/**
 * Очистка кеш-файлов
 */
function clearCache(array|string|null $keys = null): bool
{
    if ($keys === null) {
        Cache::flush();
        Setting::flush();

        return true;
    }

    $keys = (array) $keys;
    Cache::deleteMultiple($keys);

    // Настройки держат процессный memo — сбрасываем отдельно
    if (in_array('settings', $keys, true)) {
        Setting::flush();
    }

    return true;
}

/**
 * Сбрасывает все кеши фреймворка, в production сразу пересобирает кеши роутов и конфига
 */
function refreshCaches(): void
{
    Artisan::call('optimize:clear');

    if (app()->isProduction()) {
        // route:cache и config:cache поднимают внутри себя второе приложение
        // (require bootstrap/app.php), конструктор которого перехватывает
        // глобальный контейнер и фасады. Без восстановления остаток запроса
        // работает с чужим экземпляром: теряются view()->share, резолвнутые
        // сервисы и авторизация
        $app = app();

        Artisan::call('route:cache');
        Artisan::call('config:cache');

        Container::setInstance($app);
        Facade::setFacadeApplication($app);
    }

    // При opcache.validate_timestamps=0 fpm исполняет старые файлы до сброса OPcache
    if (function_exists('opcache_reset')) {
        opcache_reset();
    }
}

/**
 * Saves error logs
 */
function saveErrorLog(int $code, ?string $message = null): void
{
    // 503 не пишем: закрытие сайта отдаёт готовый ответ, а не исключение
    $errorCodes = [400, 401, 403, 404, 405, 419, 429, 500, 666];

    if (setting('errorlog') && in_array($code, $errorCodes, true)) {
        Error::query()->create([
            'code'    => $code,
            'request' => Str::substr(request()->getRequestUri(), 0, 191),
            'referer' => Str::substr((string) request()->header('referer'), 0, 191),
            'user_id' => auth()->id(),
            'message' => Str::substr((string) $message, 0, 191),
            'ip'      => getIp(),
            'brow'    => getBrowser(),
        ]);
    }
}

/**
 * Возвращает ошибку
 */
function showError(string|array $errors): HtmlString
{
    $errors = (array) $errors;

    return new HtmlString(view('app/_error', compact('errors'))->render());
}

/**
 * Get captcha
 */
function getCaptcha(): HtmlString
{
    return new HtmlString(view('app/_captcha')->render());
}

/**
 * Проверяет captcha
 */
function captchaVerify(): bool
{
    $request = request();

    if (setting('captcha_type') === 'recaptcha_v2') {
        $recaptcha = new ReCaptcha(setting('recaptcha_private'));

        $response = $recaptcha->setExpectedHostname($request->getHost())
            ->verify(CaptchaService::recaptchaToken($request), getIp());

        return $response->isSuccess();
    }

    if (setting('captcha_type') === 'recaptcha_v3') {
        $recaptcha = new ReCaptcha(setting('recaptcha_private'));

        $response = $recaptcha->setExpectedHostname($request->getHost())
            ->setExpectedAction('submit')
            ->setScoreThreshold(0.5)
            ->verify($request->input('protect'), getIp());

        return $response->isSuccess();
    }

    if (in_array(setting('captcha_type'), ['graphical', 'animated'], true)) {
        $sessionCode = (string) $request->session()->pull('protect');
        $code = $request->input('protect');

        return $sessionCode !== '' && is_string($code) && strtolower($code) === strtolower($sessionCode);
    }

    return true;
}

/**
 * Сохраняет flash уведомления
 *
 * Мост совместимости для модулей, не переведённых на redirect()->with(). Будет удалён в 15.0
 *
 * @deprecated since 10.1 - Use redirect()->with('success', 'Message') or redirect()->withErrors($validator->getErrors())
 */
function setFlash(string $status, mixed $message): void
{
    app('session')->flash($status, $message);
}

/**
 * Сохраняет POST данные введенных пользователем
 *
 * Мост совместимости для модулей, не переведённых на redirect()->withInput(). Будет удалён в 15.0
 *
 * @deprecated since 10.1 - Use $request->flash() or redirect()->withInput();
 */
function setInput(array $data): void
{
    app('session')->flash('_old_input', $data);
}

/**
 * Возвращает значение из POST данных
 *
 * Мост совместимости для модулей, не переведённых на old(). Будет удалён в 15.0
 *
 * @deprecated since 10.1 - Use old('field', 'default');
 */
function getInput(string $key, mixed $default = null): mixed
{
    if (app('session')->missing('_old_input')) {
        return $default;
    }

    $input = session('_old_input', []);

    return Arr::get($input, $key, $default);
}

/**
 * Подсвечивает блок с полем для ввода сообщения
 */
function hasError(string $field): string
{
    // Новая валидация
    if (session('errors')) {
        /** @var ViewErrorBag $errors */
        $errors = session('errors');

        return $errors->has($field) ? ' is-invalid' : ' is-valid';
    }

    $isValid = session('flash.danger') ? ' is-valid' : '';

    return session('flash.danger.' . $field) ? ' is-invalid' : $isValid;
}

/**
 * Возвращает блок с текстом ошибки
 */
function textError(string $field): ?string
{
    // Новая валидация
    if (session('errors')) {
        /** @var ViewErrorBag $errors */
        $errors = session('errors');

        return $errors->first($field);
    }

    return session('flash.danger.' . $field);
}

/**
 * Отправляет уведомления на email
 *
 * @deprecated Мост совместимости для модулей. Будет удалён в 15.0,
 *             пользоваться app(MailService::class)->send()
 */
function sendMail(string $view, array $data): bool
{
    return app(MailService::class)->send($view, $data);
}

/**
 * Возвращает расширение файла
 *
 * @deprecated будет удалено в 15.0: pathinfo($filename, PATHINFO_EXTENSION) или File::extension()
 */
function getExtension(string $filename): string
{
    return pathinfo($filename, PATHINFO_EXTENSION);
}

/**
 * Возвращает имя файла без расширения
 */
function getBodyName(string $filename): string
{
    $name = pathinfo($filename, PATHINFO_FILENAME);

    return preg_replace('/\xc2\xa0/', ' ', $name) ?? $name;
}

/**
 * Склоняет числа
 */
function plural(int $num, mixed $forms): string
{
    if (! is_array($forms)) {
        $forms = explode(',', $forms);
    }

    $forms = array_map('trim', $forms);

    $formatted = number_format($num, 0, ',', "\u{202F}");

    $n = abs($num) % 100;
    $index = match (true) {
        $n % 10 === 1 && $n !== 11                         => 0,
        $n % 10 > 1 && $n % 10 < 5 && ($n < 12 || $n > 14) => 1,
        default                                            => 2,
    };

    return $formatted . ' ' . ($forms[$index] ?? $forms[0]);
}

/**
 * RenderHtml
 */
function renderHtml(?string $text, ?string $group = null): HtmlString
{
    return HtmlRenderer::html($text, $group);
}

/**
 * Render text
 */
function renderText(?string $text): HtmlString
{
    return HtmlRenderer::text($text);
}

/**
 * Рендерит Markdown в HTML
 */
function renderMarkdown(?string $text): HtmlString
{
    return new HtmlString(Str::markdown((string) $text, [
        'html_input'         => 'escape',
        'allow_unsafe_links' => false,
        'renderer'           => ['soft_break' => "<br>\n"],
    ]));
}

/**
 * Определяет IP пользователя
 */
function getIp(): string
{
    static $ip = null;

    return $ip ??= (new CloudFlareService(request()))->ip();
}

/**
 * Определяет браузер
 */
function getBrowser(): string
{
    static $browsers = [];

    $agent = (string) request()->userAgent();

    if (isset($browsers[$agent])) {
        return $browsers[$agent];
    }

    $browser = new Browser($agent);
    $name = $browser->getBrowser();
    $parts = explode('.', $browser->getVersion(), 3);
    $version = implode('.', array_slice($parts, 0, 2));

    $result = $version === Browser::VERSION_UNKNOWN ? $name : $name . ' ' . $version;

    // Мобильные клиенты и прочие агенты парсер не знает, показываем их как есть
    if ($name === Browser::BROWSER_UNKNOWN && $agent !== '') {
        $result = $agent;
    }

    return $browsers[$agent] = mb_substr($result, 0, 25, 'utf-8');
}

/**
 * Является ли пользователь администратором
 */
function isAdmin(?string $level = null): bool
{
    $user = auth()->user();
    if (! $user) {
        return false;
    }

    $levels = array_flip(User::ADMIN_GROUPS);
    $level = $level ?? User::EDITOR;

    return isset($levels[$user->level], $levels[$level])
        && $levels[$user->level] >= $levels[$level];
}

/**
 * Возвращает объект пользователя по логину
 */
function getUserByLogin(mixed $login): ?User
{
    // ?user[]= приходит массивом: такого логина нет, а не TypeError
    return is_string($login) ? User::query()->where('login', $login)->first() : null;
}

/**
 * Возвращает объект пользователя по логину или email
 */
function getUserByLoginOrEmail(mixed $login): ?User
{
    if (! is_string($login)) {
        return null;
    }

    $field = strpos($login, '@') ? 'email' : 'login';

    return User::query()->where($field, $login)->first();
}

/**
 * Возвращает данные пользователя по ключу
 *
 * @deprecated будет удалено в 15.0: auth()->user(), auth()->id(), auth()->user()?->поле
 *
 * @return ($key is null ? User|null : mixed)
 */
function getUser(?string $key = null): mixed
{
    $user = auth()->user();

    return $key ? ($user->$key ?? null) : $user;
}

/**
 * Разбивает данные по страницам
 */
function paginate(array|Collection $items, int $perPage, array $appends = []): LengthAwarePaginator
{
    $data = $items instanceof Collection ? $items : Collection::make($items);

    $currentPage = LengthAwarePaginator::resolveCurrentPage();

    $collection = new LengthAwarePaginator(
        $data->forPage($currentPage, $perPage),
        $data->count(),
        $perPage,
        $currentPage
    );

    $collection->setPath(request()->url());
    $collection->appends($appends);

    return $collection;
}

/**
 * Возвращает сформированный код base64 картинки
 *
 * Картинка встраивается в страницу: файл может лежать рядом с шаблоном, вне public
 */
function imageBase64(string $path, array $params = []): HtmlString
{
    // Тип по содержимому: из расширения svg и jpg вышли бы несуществующие image/svg и image/jpg
    $type = File::mimeType($path) ?: 'image/' . pathinfo($path, PATHINFO_EXTENSION);
    $data = (string) file_get_contents($path);

    if (! isset($params['class'])) {
        $params['class'] = 'img-fluid';
    }

    if (empty($params['alt'])) {
        $params['alt'] = basename($path);
    }

    $strParams = [];
    foreach ($params as $key => $param) {
        $strParams[] = e($key) . '="' . e($param) . '"';
    }

    $strParams = implode(' ', $strParams);

    return new HtmlString('<img src="data:' . $type . ';base64,' . base64_encode($data) . '" ' . $strParams . '>');
}

/**
 * Возвращает форматированный список запросов
 */
function getQueryLog(): array
{
    $queries = DB::getQueryLog();

    $formattedQueries = [];

    foreach ($queries as $query) {
        foreach ($query['bindings'] as $key => $binding) {
            if (is_string($binding)) {
                $query['bindings'][$key] = ctype_print($binding) ? "'$binding'" : '[binary]';
            } else {
                $query['bindings'][$key] = $binding ?? 'null';
            }
        }

        $sql = str_replace(['%', '?'], ['%%', '%s'], $query['query']);
        $sql = vsprintf($sql, $query['bindings']);

        $formattedQueries[] = ['query' => $sql, 'time' => $query['time']];
    }

    return $formattedQueries;
}

/**
 * Возвращает настройки сайта по ключу
 */
function setting(?string $key = null, mixed $default = null): mixed
{
    $settings = Setting::getSettings();

    return $key ? ($settings[$key] ?? $default) : $settings;
}

/**
 * Получает версию
 */
function parseVersion(string $version): string
{
    $ver = explode('.', (string) strtok($version, '-'));

    return ($ver[0] ?: '0') . '.' . ($ver[1] ?? '0') . '.' . ($ver[2] ?? '0');
}

/**
 * Возвращает уникальное имя
 */
function uniqueName(?string $extension = null): string
{
    if ($extension) {
        $extension = '.' . $extension;
    }

    return str_replace('.', '', uniqid('', true)) . $extension;
}

/**
 * Возвращает список доступных тем оформления
 */
function getAvailableThemes(): array
{
    return array_map('basename', glob(resource_path('views/themes/*'), GLOB_ONLYDIR) ?: []);
}

/**
 * Возвращает список доступных языков
 *
 * @deprecated Мост совместимости для модулей и тем. Будет удалён в 15.0,
 *             используйте App\Support\Locale::available()
 */
function getAvailableLanguages(): array
{
    return Locale::available();
}

/**
 * Возвращает скрипт для js-переводов
 */
function translationScript(): string
{
    $locale = app()->getLocale();

    if ($src = rescue(static fn () => Vite::asset("lang/{$locale}.js"), null, false)) {
        return '<script src="' . $src . '"></script>';
    }

    // Язык из модуля Vite не собирает — берём main.json из его каталога
    $path = Locale::path($locale) . '/main.json';
    $json = is_file($path) ? trim((string) file_get_contents($path)) : '{}';

    return '<script>window.translations = ' . $json . '</script>';
}

/**
 * Заменяет относительные URL на абсолютные
 */
function absolutizeUrls(string $text): string
{
    $base = config('app.url');
    $text = HtmlRenderer::hidden($text);

    return preg_replace('/(href|src)="(\/[^"]*)"/', '$1="' . $base . '$2"', $text) ?? $text;
}

/**
 * Канонический URL текущей страницы: без query, но с номером страницы списка —
 * иначе страницы 2+ выглядят для поисковика дублями первой
 */
function canonicalUrl(): string
{
    $page = request()->integer('page');

    return request()->url() . ($page > 1 ? '?page=' . $page : '');
}

/**
 * Отличается ли домен сайта от APP_URL: из него строятся ссылки в письмах
 */
function isForeignAppUrl(): bool
{
    $domain = static fn (?string $host): string => preg_replace('/^www\./', '', strtolower((string) $host)) ?? '';

    return $domain(parse_url((string) config('app.url'), PHP_URL_HOST) ?: '') !== $domain(request()->getHost());
}

/**
 * Работает ли сайт с ключом шифрования из .env.example: он известен всем,
 * и подписи с зашифрованными данными можно подделать
 */
function isDefaultAppKey(): bool
{
    return trim((string) config('app.key'), '0') === '';
}
