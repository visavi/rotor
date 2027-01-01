<?php

declare(strict_types=1);

namespace App\Models;

use App\Attributes\NotFoundMessage;
use App\Casts\HtmlCast;
use App\Casts\PlaceCast;
use App\Services\UserService;
use App\Support\Registry;
use App\Traits\SearchableTrait;
use App\Traits\SortableTrait;
use App\Traits\UploadTrait;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Authenticatable;
use Illuminate\Auth\MustVerifyEmail;
use Illuminate\Auth\Passwords\CanResetPassword;
use Illuminate\Contracts\Auth\Access\Authorizable as AuthorizableContract;
use Illuminate\Contracts\Auth\Authenticatable as AuthenticatableContract;
use Illuminate\Contracts\Auth\CanResetPassword as CanResetPasswordContract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Foundation\Auth\Access\Authorizable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File as FileSystem;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Class User
 *
 * @property int                  $id
 * @property string               $login
 * @property string               $password
 * @property string|null          $email
 * @property string               $level
 * @property string               $name
 * @property string               $country
 * @property string               $city
 * @property string               $language
 * @property string|null          $info
 * @property string               $site
 * @property string               $phone
 * @property string|null          $gender
 * @property string               $birthday
 * @property string               $themes
 * @property string               $timezone
 * @property int                  $point
 * @property int                  $money
 * @property string|null          $status
 * @property string|null          $color
 * @property string|null          $avatar
 * @property string|null          $picture
 * @property int                  $rating
 * @property int                  $posrating
 * @property int                  $negrating
 * @property int                  $sendprivatmail
 * @property int                  $newchat
 * @property bool                 $notify_mention
 * @property bool                 $notify_reply
 * @property bool                 $notify_comment
 * @property string|null          $apikey
 * @property string|null          $subscribe
 * @property string               $remember_token
 * @property string|null          $confirm_token
 * @property CarbonImmutable|null $timeban
 * @property CarbonImmutable|null $timebonus
 * @property CarbonImmutable|null $adult_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable      $created_at
 * @property-read Collection<Dialogue> $dialogues
 * @property-read int $newprivat устарело, будет удалено в 15.0
 */
#[NotFoundMessage('validator.user')]
class User extends Model implements AuthenticatableContract, AuthorizableContract, CanResetPasswordContract
{
    use Authenticatable;
    use Authorizable;
    use CanResetPassword;

    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory;
    use MustVerifyEmail;
    use Notifiable;
    use SearchableTrait;
    use SortableTrait;
    use UploadTrait;

    public const string BOSS = 'boss';   // Владелец
    public const string ADMIN = 'admin';  // Админ
    public const string MODER = 'moder';  // Модератор
    public const string EDITOR = 'editor'; // Редактор
    public const string USER = 'user';   // Пользователь
    public const string PENDED = 'pended'; // Ожидающий
    public const string BANNED = 'banned'; // Забаненный

    /**
     * Символы управления направлением текста: U+202A–202E и U+2066–2069
     */
    private const array BIDI_CONTROLS = [
        "\u{202A}", "\u{202B}", "\u{202C}", "\u{202D}", "\u{202E}",
        "\u{2066}", "\u{2067}", "\u{2068}", "\u{2069}",
    ];

    /**
     * Администраторы
     */
    public const array ADMIN_GROUPS = [
        self::EDITOR,
        self::MODER,
        self::ADMIN,
        self::BOSS,
    ];

    /**
     * Участники
     */
    public const array USER_GROUPS = [
        self::USER,
        self::EDITOR,
        self::MODER,
        self::ADMIN,
        self::BOSS,
    ];

    /**
     * Все пользователи
     */
    public const array ALL_GROUPS = [
        self::BANNED,
        self::PENDED,
        self::USER,
        self::EDITOR,
        self::MODER,
        self::ADMIN,
        self::BOSS,
    ];

    /**
     * Genders
     */
    public const string MALE = 'male';
    public const string FEMALE = 'female';

    /**
     * The name of the "updated at" column.
     *
     * updated_at управляется вручную (время последнего визита, пишет Metrika),
     * поэтому Eloquent не должен трогать его на каждом update()
     */
    public const ?string UPDATED_AT = null;

    /**
     * The attributes that aren't mass assignable.
     */
    protected $guarded = [];

    /**
     * The attributes that should be hidden for arrays.
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Директория загрузки файлов
     */
    public string $uploadPath = '/uploads/pictures';

    /**
     * Директория загрузки аватаров
     */
    public string $uploadAvatarPath = '/uploads/avatars';

    /**
     * Morph name
     */
    public static string $morphName = 'users';

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'info'       => HtmlCast::class . ':nullable',
            'country'    => PlaceCast::class . ':nullable',
            'city'       => PlaceCast::class . ':nullable',
            'updated_at' => 'datetime',
            'timeban'    => 'datetime',
            'timebonus'  => 'datetime',
            'adult_at'   => 'datetime',
        ];
    }

    /**
     * Возвращает поля участвующие в поиске
     */
    public function searchableFields(): array
    {
        return ['login', 'name', 'info', 'site', 'status'];
    }

    /**
     * Get info
     */
    public function getInfo(): HtmlString
    {
        return renderHtml($this->info);
    }

    /**
     * Возвращает список сортируемых полей
     */
    protected static function sortableFields(): array
    {
        return [
            'point'   => ['field' => 'point', 'label' => __('users.assets')],
            'rating'  => ['field' => 'rating', 'label' => __('users.reputation')],
            'money'   => ['field' => 'money', 'label' => __('users.moneys')],
            'created' => ['field' => 'created_at', 'label' => __('main.registration_date')],
            'updated' => ['field' => 'updated_at', 'label' => __('users.last_visit')],
        ];
    }

    /**
     * Is admin
     */
    public function isAdmin(?string $level = null): bool
    {
        $level = $level ?? self::EDITOR;
        $levels = array_flip(self::ADMIN_GROUPS);

        return isset($levels[$this->level], $levels[$level])
            && $levels[$this->level] >= $levels[$level];
    }

    /**
     * Связь с таблицей online
     */
    public function online(): BelongsTo
    {
        return $this->belongsTo(Online::class, 'id', 'user_id')->withDefault();
    }

    /**
     * Связь с личными сообщениями пользователя
     */
    public function dialogues(): HasMany
    {
        return $this->hasMany(Dialogue::class, 'user_id');
    }

    /**
     * Возвращает последний бан
     */
    public function lastBan(): HasOne
    {
        return $this->hasOne(Banhist::class, 'user_id', 'id')
            ->whereIn('type', ['ban', 'change'])
            ->orderByDesc('created_at')
            ->withDefault();
    }

    /**
     * Возвращает имя или логин пользователя
     */
    public function getName(): string
    {
        if ($this->exists) {
            return $this->name ?: $this->login;
        }

        return setting('deleted_user');
    }

    /**
     * Возвращает ссылку на профиль пользователя
     */
    public function getProfile(): HtmlString
    {
        if ($this->id) {
            $admin = null;
            $name = e($this->getName());

            if ($this->color) {
                $name = '<span style="color:' . $this->color . '">' . $name . '</span>';
            }

            if (in_array($this->level, self::ADMIN_GROUPS, true)) {
                $admin = ' <i class="fas fa-xs fa-star text-info" title="' . $this->getLevel() . '"></i>';
            }

            $html = '<a class="section-author fw-bold" href="' . route('users.user', ['login' => $this->login]) . '" data-login="' . $this->login . '">' . $name . '</a>';

            return new HtmlString($html . $admin);
        }

        $html = '<span class="section-author fw-bold" data-login="' . setting('deleted_user') . '">' . setting('deleted_user') . '</span>';

        return new HtmlString($html);
    }

    /**
     * Иконка пола пользователя; пол не указан — пусто
     */
    public function getGender(): HtmlString
    {
        return new HtmlString(match ($this->gender) {
            self::FEMALE => '<i class="fa fa-female fa-lg"></i>',
            self::MALE   => '<i class="fa fa-male fa-lg"></i>',
            default      => '',
        });
    }

    /**
     * Места из анкет по началу названия: [название => число анкет], частые первыми
     *
     * Подсказки города и страны в анкете и в модулях (город объявления).
     * $min отсекает единичные варианты вроде «в деревне у бабушки»
     *
     * @return array<string, int>
     */
    public static function placeCounts(string $field, string $prefix, int $min = 1, int $limit = 10): array
    {
        if (! in_array($field, ['city', 'country'], true)) {
            throw new \InvalidArgumentException('Unknown place field: ' . $field);
        }

        return self::query()
            ->selectRaw($field . ', count(*) as total')
            ->where($field, 'like', addcslashes($prefix, '%_\\') . '%')
            ->groupBy($field)
            ->having('total', '>=', $min)
            ->orderByDesc('total')
            ->orderBy($field)
            ->limit($limit)
            ->toBase()
            ->pluck('total', $field)
            ->map(static fn ($total) => (int) $total)
            ->all();
    }

    /**
     * Возвращает название уровня по ключу
     */
    public static function getLevelByKey(string $level): string
    {
        return match ($level) {
            self::BOSS   => __('main.boss'),
            self::ADMIN  => __('main.admin'),
            self::MODER  => __('main.moder'),
            self::EDITOR => __('main.editor'),
            self::USER   => __('main.user'),
            self::PENDED => __('main.pended'),
            self::BANNED => __('main.banned'),
            default      => setting('statusdef'),
        };
    }

    /**
     * Возвращает уровень пользователя
     */
    public function getLevel(): string
    {
        return self::getLevelByKey($this->level);
    }

    /**
     * Пользователь по логину или 404 с текстом модели; ?user[]= — тоже 404, а не TypeError
     */
    public static function findByLoginOrFail(mixed $login): self
    {
        if (! is_string($login)) {
            throw (new ModelNotFoundException())->setModel(self::class);
        }

        return self::query()->where('login', $login)->firstOrFail();
    }

    /**
     * Возвращает карту login => name для резолва упоминаний
     *
     * @return array<string, string>
     */
    public static function names(): array
    {
        static $names = null;

        return $names ??= Cache::rememberForever('users', static fn () => self::query()
            ->whereNotNull('name')
            ->where('name', '!=', '')
            ->pluck('name', 'login')
            ->all());
    }

    /**
     * Is user online
     */
    public function isOnline(): bool
    {
        if (! $this->id) {
            return false;
        }

        static $visits;

        if (! $visits) {
            $visits = Cache::remember('visit', 10, static function () {
                return Online::query()
                    ->whereNotNull('user_id')
                    ->pluck('user_id', 'user_id')
                    ->all();
            });
        }

        return isset($visits[$this->id]);
    }

    /**
     * User online status
     */
    public function getOnline(): HtmlString
    {
        $online = '';

        if ($this->isOnline()) {
            $online = '<div class="user-status bg-success" title="' . __('main.online') . '"></div>';
        }

        return new HtmlString($online);
    }

    /**
     * Get last visit
     */
    public function getVisit(): string
    {
        if ($this->isOnline()) {
            $visit = __('main.online');
        } else {
            $visit = dateFixed($this->updated_at);
        }

        return $visit;
    }

    /**
     * Возвращает статус пользователя
     */
    public function getStatus(): HtmlString|string
    {
        static $status;

        if (! $this->id) {
            return setting('statusdef');
        }

        if (! $status) {
            $status = $this->getStatuses(6 * 3600);
        }

        if (isset($status[$this->id])) {
            return new HtmlString($status[$this->id]);
        }

        return setting('statusdef');
    }

    /**
     * Возвращает аватар пользователя
     */
    public function getAvatar(): HtmlString
    {
        if (! $this->id) {
            return $this->getAvatarGuest();
        }

        if ($this->avatar && file_exists(public_path($this->avatar))) {
            $avatar = $this->getAvatarImage();
        } else {
            $avatar = $this->getAvatarDefault();
        }

        return new HtmlString('<a href="' . route('users.user', ['login' => $this->login]) . '">' . $avatar . '</a> ');
    }

    /**
     * Возвращает изображение аватара
     */
    public function getAvatarImage(): HtmlString
    {
        if (! $this->id) {
            return $this->getAvatarGuest();
        }

        if ($this->avatar && file_exists(public_path($this->avatar))) {
            return new HtmlString('<img class="avatar-default rounded-circle" src="' . $this->avatar . '" alt="">');
        }

        return $this->getAvatarDefault();
    }

    /**
     * Get guest avatar
     */
    public function getAvatarGuest(): HtmlString
    {
        return new HtmlString('<span class="avatar-default avatar-guest rounded-circle"><i class="fas fa-user"></i></span> ');
    }

    /**
     * Возвращает аватар для пользователя по умолчанию
     */
    private function getAvatarDefault(): HtmlString
    {
        $name = $this->getName();
        $color = '#' . substr(dechex(crc32($this->login)), 0, 6);
        $letter = mb_strtoupper(Str::substr($name, 0, 1), 'utf-8');

        return new HtmlString('<span class="avatar-default rounded-circle" style="background:' . $color . '">' . e($letter) . '</span>');
    }

    /**
     * Кеширует статусы пользователей
     */
    public function getStatuses(int $seconds): array
    {
        return Cache::remember('status', $seconds, static function () {
            $users = self::query()
                ->select('users.id', 'users.status', 'status.name', 'status.color')
                ->leftJoin('status', static function (JoinClause $join) {
                    $join->whereRaw('users.point between status.topoint and status.point');
                })
                // Персональный статус бывает и без актива: его ставит админ или продаёт модуль
                ->where(static fn (Builder $query) => $query
                    ->where('users.point', '>', 0)
                    ->orWhereNotNull('users.status'))
                ->toBase()
                ->get();

            $statuses = [];
            foreach ($users as $user) {
                if ($user->status) {
                    $statuses[$user->id] = '<span class="text-danger">' . e((string) $user->status) . '</span>';
                    continue;
                }

                if ($user->color) {
                    $statuses[$user->id] = '<span style="color:' . $user->color . '">' . e((string) $user->name) . '</span>';
                    continue;
                }

                $statuses[$user->id] = e((string) $user->name);
            }

            return $statuses;
        });
    }

    /**
     * increment и decrement несохранённого пользователя ничего не меняют
     *
     * Связь withDefault отдаёт пустую модель удалённого автора, а Eloquent на ней
     * обновляет всю таблицу: награда за его запись доставалась всем пользователям
     */
    protected function incrementOrDecrement($column, $amount, $extra, $method)
    {
        return $this->exists ? parent::incrementOrDecrement($column, $amount, $extra, $method) : 0;
    }

    protected function incrementOrDecrementEach(array $columns, array $extra, string $method)
    {
        return $this->exists ? parent::incrementOrDecrementEach($columns, $extra, $method) : 0;
    }

    /**
     * Списывает деньги, только если на счёте хватает
     *
     * Баланс проверяется в самом запросе: два параллельных списания
     * проходят проверку в коде оба, и без условия счёт ушёл бы в минус
     */
    public function chargeMoney(int $amount): bool
    {
        if ($amount < 0) {
            throw new InvalidArgumentException('Сумма списания не может быть отрицательной');
        }

        // Бесплатная покупка: MySQL считает изменённые строки, а money - 0 строку не меняет
        if ($amount === 0) {
            return true;
        }

        $charged = static::query()
            ->whereKey($this->id)
            ->where('money', '>=', $amount)
            ->decrement('money', $amount);

        if (! $charged) {
            return false;
        }

        $this->money -= $amount;
        $this->syncOriginalAttribute('money');

        return true;
    }

    /**
     * Отправляет приватное сообщение
     */
    public function sendMessage(?self $author, string $text, bool $withAuthor = true): Message
    {
        return (new Message())->createDialogue($this, $author, $text, $withAuthor);
    }

    /**
     * Возвращает количество писем пользователя
     */
    public function getCountMessages(): int
    {
        return Dialogue::query()->where('user_id', $this->id)->count();
    }

    /**
     * Возвращает количество непрочитанных сообщений
     *
     * Раньше это была колонка users.newprivat: её увеличивали при отправке, но
     * не убавляли при прочтении, и счётчик расходился с диалогами в обе стороны.
     * Считается по индексу (user_id, reading), подсчёт идёт внутри индекса.
     *
     * Результат намеренно не запоминается: кеш пришлось бы сбрасывать руками
     * после каждой отметки о прочтении, а это ровно тот способ разойтись
     * с данными, ради которого колонку и убрали.
     *
     * Метод, а не свойство: на каждое обращение уходит запрос, и в коде это
     * должно быть видно. В выборках не работает — фильтровать и сортировать
     * только через whereHas('dialogues'), как в команде add:subscribers
     */
    public function getCountNewMessages(): int
    {
        return Dialogue::query()
            ->where('user_id', $this->id)
            ->where('reading', 0)
            ->count();
    }

    /**
     * Имя без символов управления направлением текста
     *
     * Они разворачивают текст на экране: «\u{202E}nimdA» выглядит как «Admin».
     * Вырезаются при сохранении, поэтому любой путь — сайт, API, админка,
     * вход через соцсети — пишет уже чистое имя, а вывод экранирует только e()
     */
    protected function name(): Attribute
    {
        return Attribute::set(static fn (?string $value): ?string => self::stripBidi($value));
    }

    /**
     * Статус без символов управления направлением текста, как и имя
     */
    protected function status(): Attribute
    {
        return Attribute::set(static fn (?string $value): ?string => self::stripBidi($value));
    }

    private static function stripBidi(?string $value): ?string
    {
        return $value === null ? null : str_replace(self::BIDI_CONTROLS, '', $value);
    }

    /**
     * Количество непрочитанных сообщений в виде свойства
     *
     * До 14.7 это была колонка, и `$user->newprivat` стоит в сторонних темах
     * и переопределениях из resources/custom/views. Мост оставлен, чтобы
     * обновление в пределах 14.x не гасило бейдж в чужой вёрстке молча.
     *
     * @deprecated будет удалено в 15.0, пользоваться getCountNewMessages()
     */
    protected function newprivat(): Attribute
    {
        return Attribute::get(fn (): int => $this->getCountNewMessages());
    }

    /**
     * Удаляет записи пользователя из всех таблиц
     */
    public function delete(): ?bool
    {
        return DB::transaction(function () {
            FileSystem::delete([public_path((string) $this->picture), public_path((string) $this->avatar)]);

            // Текст сообщения удаляется вместе с последним диалогом, у второй стороны переписка остается
            Dialogue::query()
                ->where('user_id', $this->id)
                ->lazyById()
                ->each(static fn (Dialogue $dialogue) => $dialogue->delete());

            Banhist::query()->where('user_id', $this->id)->delete();

            foreach (Registry::$onDeleteUser as $callback) {
                $callback($this);
            }

            return parent::delete();
        });
    }

    /**
     * Check user banned
     */
    public function isBanned(): bool
    {
        return $this->level === self::BANNED;
    }

    /**
     * Действует ли бан: срок не вышел или его нет вовсе
     */
    public function hasActiveBan(): bool
    {
        return $this->isBanned() && (! $this->timeban || $this->timeban->isFuture());
    }

    /**
     * Снимает бан: не подтвердивший почту до бана подтверждает её и после
     *
     * Токен подтверждения есть только у ожидающих, остальным он обнуляется вместе со сменой уровня
     */
    public function liftBan(): void
    {
        $isPended = UserService::isEmailConfirm() && $this->confirm_token !== null;

        $this->update([
            'level'         => $isPended ? self::PENDED : self::USER,
            'timeban'       => null,
            'confirm_token' => $isPended ? $this->confirm_token : null,
        ]);
    }

    /**
     * Check user pended
     */
    public function isPended(): bool
    {
        return UserService::isEmailConfirm() && $this->level === self::PENDED;
    }

    /**
     * Check user active
     */
    public function isActive(): bool
    {
        return in_array($this->level, self::USER_GROUPS, true);
    }

    /**
     * Меняет пароль и API-токен, если он был
     *
     * Со старым токеном тот, кто узнал пароль, остался бы в аккаунте. Сессии
     * на других устройствах закрывает AuthenticateSession
     */
    public function setPassword(string $password): void
    {
        $this->update([
            'password' => Hash::make($password),
            'apikey'   => $this->apikey ? Str::random(32) : null,
        ]);
    }

    /**
     * Начисляет ежедневный бонус
     *
     * Возвращает текст уведомления, если бонус начислен, иначе null.
     * Сессию не трогает — за показ уведомления отвечает вызывающий код
     */
    public function gettingBonus(): ?string
    {
        if (! $this->isActive() || ($this->timebonus && $this->timebonus->gte(now()->subHours(23)))) {
            return null;
        }

        $bonus = (int) setting('bonusmoney');
        $now = now();

        // Срок проверяется ещё раз самим запросом: открытые разом страницы получали бонус каждая
        $granted = static::query()
            ->whereKey($this->id)
            ->where(static fn (Builder $query) => $query
                ->whereNull('timebonus')
                ->orWhere('timebonus', '<', $now->subHours(23)))
            ->increment('money', $bonus, ['timebonus' => $now]);

        if (! $granted) {
            return null;
        }

        $this->forceFill(['money' => $this->money + $bonus, 'timebonus' => $now])
            ->syncOriginalAttributes(['money', 'timebonus']);

        return __('main.daily_bonus', ['money' => plural(setting('bonusmoney'), setting('moneyname'))]);
    }
}
