<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * Контент 18+: включён ли на сайте и подтвердил ли посетитель возраст
 *
 * Подтверждение вошедшего хранится в аккаунте, гостя — в cookie. Содержимое решает
 * отдавать сервер: спрятанное скриптом осталось бы в коде страницы
 */
class AdultService
{
    public const string DISABLED = 'disabled';
    public const string ALL = 'all';
    public const string USERS = 'users';

    public const int AGE = 18;

    public const string COOKIE = 'adult';

    private const int COOKIE_MINUTES = 60 * 24 * 30;

    /**
     * Режим из настроек сайта, неизвестный — выключено
     */
    public static function mode(): string
    {
        $mode = setting('adult_content');

        return in_array($mode, [self::ALL, self::USERS], true) ? $mode : self::DISABLED;
    }

    /**
     * Включён ли 18+ на сайте: выключенный открывает и отмеченные записи, отметки остаются в базе
     */
    public static function enabled(): bool
    {
        return self::mode() !== self::DISABLED;
    }

    /**
     * Подтвердил ли посетитель возраст
     *
     * Cookie гостя на вошедшего не действует: за одним компьютером бывают разные люди
     */
    public static function confirmed(): bool
    {
        if (! self::enabled()) {
            return false;
        }

        $user = auth()->user();

        if ($user) {
            return $user->adult_at !== null && ! self::isMinor($user);
        }

        return self::mode() === self::ALL && Cookie::get(self::COOKIE) === '1';
    }

    /**
     * Действует ли на записи отметка 18+
     */
    public static function marked(?Model $post): bool
    {
        // Сначала отметка: у обычных записей настройку читать незачем
        return $post?->getAttribute('adult') && self::enabled();
    }

    /**
     * Скрыто ли содержимое записи; записи без трейта AdultTrait открыты всегда
     */
    public static function hides(?Model $post): bool
    {
        return $post !== null && method_exists($post, 'isAdultHidden') && $post->isAdultHidden();
    }

    /**
     * Может ли посетитель подтвердить возраст
     */
    public static function canConfirm(): bool
    {
        $user = auth()->user();

        return match (self::mode()) {
            self::ALL   => ! $user || ! self::isMinor($user),
            self::USERS => $user && ! self::isMinor($user),
            default     => false,
        };
    }

    /**
     * Запоминает подтверждение
     */
    public static function confirm(): void
    {
        $user = auth()->user();

        if ($user) {
            $user->update(['adult_at' => now()]);

            return;
        }

        Cookie::queue(self::COOKIE, '1', self::COOKIE_MINUTES);
    }

    /**
     * Указан ли в анкете возраст меньше 18. Дата необязательна: без неё верим кнопке
     */
    public static function isMinor(User $user): bool
    {
        if (! preg_match('/^(\d{2})\.(\d{2})\.(\d{4})$/', (string) $user->birthday, $date) || ! checkdate((int) $date[2], (int) $date[1], (int) $date[3])) {
            return false;
        }

        return CarbonImmutable::create((int) $date[3], (int) $date[2], (int) $date[1])?->addYears(self::AGE)->isFuture() ?? false;
    }

    /**
     * Отметка из формы для сохранения: пусто, если поле не пришло или менять её нельзя
     *
     * Снять отметку с записи может только администрация: иначе автор убрал бы
     * и ту, что поставил модератор
     *
     * @param bool $marked отмечена ли запись сейчас
     *
     * @return array{adult?: bool}
     */
    public static function field(Request $request, bool $marked = false): array
    {
        if (! self::enabled() || ! $request->has('adult')) {
            return [];
        }

        $adult = $request->boolean('adult');

        return $adult || ! $marked || isAdmin() ? ['adult' => $adult] : [];
    }
}
