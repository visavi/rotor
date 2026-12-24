<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\User;
use App\Services\MetrikaService;
use App\Support\Locale;
use Illuminate\Http\Request;

trait AuthenticatesToken
{
    /**
     * Авторизует владельца токена и отмечает визит
     */
    protected function authenticateToken(string $token, Request $request, MetrikaService $metrikaService): void
    {
        if (! $user = $this->findUserByToken($token)) {
            abort(401, 'Unauthorized');
        }

        if ($user->level === User::BANNED) {
            abort(403, 'User banned');
        }

        // Как на сайте: до подтверждения почты доступны только профиль и повторное письмо
        if ($user->isPended() && ! $this->isAllowedForPended($request)) {
            abort(403, __('users.profile_not_confirmed'));
        }

        auth()->setUser($user);

        // Язык профиля важнее Accept-Language, который поставила группа api
        Locale::apply($user->language);

        $metrikaService->saveVisit($user, $request);
    }

    /**
     * Доступно до подтверждения почты: просмотр своего профиля и повторное письмо
     */
    protected function isAllowedForPended(Request $request): bool
    {
        return $request->is('api/user/verify') || ($request->is('api/user') && $request->isMethod('GET'));
    }

    /**
     * Владелец токена
     *
     * Формат проверяется до запроса: MySQL не различает строки с пробелами в конце,
     * и токен из одного пробела совпал бы с пустым значением в базе
     */
    protected function findUserByToken(?string $token): ?User
    {
        if (! $token || ! preg_match('/^[A-Za-z0-9]{32}$/D', $token)) {
            return null;
        }

        return User::query()->where('apikey', $token)->first();
    }
}
