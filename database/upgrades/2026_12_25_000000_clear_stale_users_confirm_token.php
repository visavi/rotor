<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    /**
     * Токен подтверждения оставался и у активных аккаунтов. Теперь по нему после бана
     * возвращается уровень ожидающего, а такие аккаунты через сутки удаляются
     */
    public function up(): void
    {
        DB::table('users')
            ->where('level', '<>', User::PENDED)
            ->whereNotNull('confirm_token')
            ->update(['confirm_token' => null]);
    }

    public function down(): void
    {
        // Старые токены не восстанавливаются
    }
};
