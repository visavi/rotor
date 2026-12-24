<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Неудачные входы в аккаунт — общий счёт для сайта и API
 *
 * Лимиты по адресу не видят подбора с тысячи адресов. После серии неудач нужна
 * капча, а не блокировка: чужими попытками нельзя закрыть вход владельцу
 */
class LoginGuard
{
    /** Неудач за час, после которых нужна капча */
    public const int FREE_ATTEMPTS = 10;

    public function needsCaptcha(string $login, ?User $user): bool
    {
        return RateLimiter::tooManyAttempts($this->key($login, $user), self::FREE_ATTEMPTS);
    }

    public function fail(string $login, ?User $user): void
    {
        RateLimiter::increment($this->key($login, $user), 3600);
    }

    /**
     * Логин и почта считаются отдельно: по общему счёту видно, чья это почта.
     * Несуществующий аккаунт считается так же, как настоящий: база не различает
     * регистр и диакритику, поэтому строка приводится к одному написанию
     */
    private function key(string $login, ?User $user): string
    {
        $type = str_contains($login, '@') ? 'email' : 'login';

        $login = mb_strtolower($user->$type ?? $login);

        return 'login-failed:' . $type . ':' . sha1(Str::ascii($login) ?: $login);
    }
}
