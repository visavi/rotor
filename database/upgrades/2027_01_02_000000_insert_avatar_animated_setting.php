<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            ['name' => 'avatar_animated', 'value' => 0],
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('name', 'avatar_animated')->delete();
    }
};
