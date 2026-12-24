<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Class Flood
 *
 * @property int             $id
 * @property int             $user_id
 * @property string          $uid
 * @property string          $page
 * @property int             $attempts
 * @property CarbonImmutable $created_at
 */
class Flood extends Model
{
    /** @use HasFactory<\Database\Factories\FloodFactory> */
    use HasFactory;

    /**
     * Indicates if the model should be timestamped.
     */
    public $timestamps = false;

    /**
     * The attributes that aren't mass assignable.
     */
    protected $guarded = [];

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'user_id'    => 'int',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Возвращает связь пользователя
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withDefault();
    }

    /**
     * Определяет время антифлуда
     */
    public function getPeriod(): int
    {
        if (isAdmin()) {
            return 0;
        }

        $userPoint = auth()->user()?->point;
        $period = setting('floodstime');

        if ($userPoint >= 100) {
            $period = round(setting('floodstime') / 2);
        }

        if ($userPoint >= 300) {
            $period = round(setting('floodstime') / 3);
        }

        if ($userPoint >= 500) {
            $period = round(setting('floodstime') / 6);
        }

        return (int) $period;
    }

    /**
     * Проверяет сообщение на флуд
     *
     * @param int $attempts кол. попыток
     */
    public function isFlood(int $attempts = 1): bool
    {
        self::query()->where('created_at', '<', now())->delete();

        $flood = self::query()
            ->where('uid', $this->getUid())
            ->where('page', $this->getPage())
            ->first();

        return $flood && $flood->attempts >= $attempts;
    }

    /**
     * Сохраняет состояние
     */
    public function saveState(int $period = 0): void
    {
        $period = $period ?: $this->getPeriod();

        if (empty($period)) {
            return;
        }

        self::query()->updateOrCreate([
            'uid'  => $this->getUid(),
            'page' => $this->getPage(),
        ], [
            'created_at' => now()->addSeconds($period),
        ])->increment('attempts');
    }

    /**
     * Страница, на которой считаются попытки
     *
     * Адрес маршрута, а не путь запроса: /%6cogin ведёт туда же, что /login, но считался
     * отдельно, и антифлуд с капчей обходились другим написанием. Номер записи остаётся:
     * ответы в разных темах считаются порознь, а сообщения разным получателям — вместе.
     * Обрезается по длине колонки: строгий MySQL длинное значение не пропустит
     */
    private function getPage(): string
    {
        $route = request()->route();
        $id = $route?->parameter('id');
        $page = $route
            ? str_replace('{id}', is_scalar($id) ? (string) (int) $id : '', $route->uri())
            : request()->decodedPath();

        return Str::substr('/' . ltrim($page, '/'), 0, 191);
    }

    /**
     * Get uid
     */
    private function getUid(): string
    {
        return md5((string) (auth()->id() ?? getIp()));
    }
}
