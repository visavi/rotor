<?php

declare(strict_types=1);

namespace App\Traits;

use App\Services\AdultService;

/**
 * Отметка 18+ на записи, в таблице нужна колонка adult
 *
 * @property bool $adult
 */
trait AdultTrait
{
    public function initializeAdultTrait(): void
    {
        $this->mergeCasts(['adult' => 'bool']);
    }

    /**
     * Скрыто ли содержимое от посетителя: автору и администрации запись видна всегда
     */
    public function isAdultHidden(): bool
    {
        if (! AdultService::marked($this) || AdultService::confirmed()) {
            return false;
        }

        $user = auth()->user();

        return ! $user || ((int) $this->getAttribute('user_id') !== $user->id && ! $user->isAdmin());
    }
}
