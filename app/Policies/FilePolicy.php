<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\File;
use App\Models\Message;
use App\Models\User;

/**
 * Права на вложения записей
 */
class FilePolicy
{
    /**
     * Удаляет и переставляет вложение его автор или администрация
     *
     * Личная переписка — только автор: по номеру файла сотрудник дотянулся бы до чужого диалога
     */
    public function delete(User $user, File $file): bool
    {
        return $file->user_id === $user->id || ($user->isAdmin() && $file->relate_type !== Message::$morphName);
    }
}
