<?php

declare(strict_types=1);

namespace App\Models;

use App\Attributes\ClearsCache;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

/**
 * Class Ban
 *
 * @property int             $id
 * @property string          $ip
 * @property int             $user_id
 * @property CarbonImmutable $created_at
 */
#[ClearsCache('ipBan')]
class Ban extends Model
{
    /** @use HasFactory<\Database\Factories\BanFactory> */
    use HasFactory;

    /**
     * The table associated with the model.
     */
    protected $table = 'ban';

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
     * Заблокирован ли адрес
     */
    public static function isBannedIp(string $ip): bool
    {
        $bannedIps = Cache::rememberForever('ipBan', static fn () => self::query()->pluck('id', 'ip')->toArray());

        return isset($bannedIps[$ip]);
    }

    /**
     * Возвращает связь пользователя
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withDefault();
    }
}
