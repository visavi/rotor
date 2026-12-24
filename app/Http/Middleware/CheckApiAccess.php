<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Ban;
use App\Traits\AuthenticatesToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckApiAccess
{
    use AuthenticatesToken;

    /**
     * Закрытый сайт и бан по IP действуют и в API, как в группе web
     *
     * Токен проверяется здесь, а не в check.token: он стоит не на всех маршрутах
     */
    public function handle(Request $request, Closure $next): Response
    {
        $closed = (int) setting('closedsite');
        $bannedIp = Ban::isBannedIp(getIp());

        if (! $closed && ! $bannedIp) {
            return $next($request);
        }

        $user = $this->findUserByToken($request->bearerToken());

        // Забаненному и неподтверждённому сайт закрыт так же, как гостю; профиль проверит check.token
        if ($user?->isBanned() || ($user?->isPended() && ! $this->isAllowedForPended($request))) {
            $user = null;
        }

        if ($user?->isAdmin()) {
            return $next($request);
        }

        if ($bannedIp) {
            abort(429, __('errors.too_many_requests'));
        }

        // Вход и настройки приложения доступны всегда, регистрация — если сайт закрыт только от гостей
        $isOpen = $request->is('api/auth', 'api/captcha', 'api/config')
            || ($closed === 1 && ($user || $request->is('api/register', 'api/recovery')));

        if (! $isOpen) {
            abort(403, $closed === 1 ? __('main.not_authorized') : __('main.site_closed'));
        }

        return $next($request);
    }
}
