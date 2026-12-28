<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SearchImportTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        // Команда шлёт DDL: неявный COMMIT переживает откат, поэтому базу
        // следующему тесту собираем заново
        RefreshDatabaseState::$migrated = false;

        // Импорт отключает события соединения, а откату транзакции они нужны
        DB::connection()->setEventDispatcher($this->app['events']);

        parent::tearDown();
    }

    public function testFullImportRebuildsFullTextIndex(): void
    {
        $user = User::factory()->create(['login' => 'searchimport']);
        DB::table('search')->delete();

        $this->artisan('search:import')->expectsOutputToContain('Rebuilding fulltext index')->assertSuccessful();

        $this->assertTrue(Schema::hasIndex('search', 'search_text_fulltext'));
        $this->assertSame([$user->id], DB::table('search')
            ->where('relate_type', User::$morphName)
            ->whereFullText('text', 'searchimport', ['mode' => 'boolean'])
            ->pluck('relate_id')->all());

        // Пропавший индекс импорт возвращает, а импорт одного раздела его не трогает
        Schema::table('search', static fn ($table) => $table->dropFullText(['text']));
        $this->artisan('search:import --model=User')->assertSuccessful();
        $this->assertFalse(Schema::hasIndex('search', 'search_text_fulltext'));

        $this->artisan('search:import')->assertSuccessful();
        $this->assertTrue(Schema::hasIndex('search', 'search_text_fulltext'));
    }
}
