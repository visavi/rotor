<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            ['name' => 'adult_content', 'value' => 'disabled'],
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('name', 'adult_content')->delete();
    }
};
