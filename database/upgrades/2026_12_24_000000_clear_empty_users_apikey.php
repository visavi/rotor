<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    /**
     * Удалённый токен API хранился пустой строкой, а MySQL считает её равной строке
     * из пробелов: по такому токену гость входил в чужой аккаунт
     */
    public function up(): void
    {
        DB::table('users')->where('apikey', '')->update(['apikey' => null]);
    }

    public function down(): void
    {
        // Пустые токены не восстанавливаются
    }
};
