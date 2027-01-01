<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasColumn('users', 'adult_at')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            // Когда подтвердил, что ему есть 18, null — не подтверждал
            $table->dateTime('adult_at')->nullable()->after('remember_token');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('users', 'adult_at')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('adult_at');
        });
    }
};
