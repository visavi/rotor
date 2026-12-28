<?php

namespace Tests\Feature\Admin;

use App\Models\Search;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class SearchControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $boss;

    protected function setUp(): void
    {
        parent::setUp();

        $this->overrideSetting('app_installed', 1);

        // Поиск лежит в группе check.admin:boss (routes/admin.php:147)
        $this->boss = User::factory()->boss()->create(['login' => 'boss_search']);
    }

    public function testIndexIsShown(): void
    {
        $this->actingAs($this->boss)
            ->get('/admin/search')
            ->assertOk();
    }

    public function testTotalIsSumOfSections(): void
    {
        Search::query()->delete();

        foreach (['users' => 2, 'comments' => 1] as $type => $count) {
            for ($i = 1; $i <= $count; $i++) {
                Search::query()->create(['text' => 'text', 'relate_type' => $type, 'relate_id' => $i, 'created_at' => now()]);
            }
        }

        $this->actingAs($this->boss)
            ->get('/admin/search')
            ->assertOk()
            ->assertViewHas('count', 3)
            ->assertSee(__('main.total') . ': 3');
    }

    public function testImportRunsCommandAndRedirects(): void
    {
        Artisan::spy();

        $response = $this->actingAs($this->boss)
            ->post('/admin/search/import');

        $response->assertRedirect(route('admin.search.index'));

        Artisan::shouldHaveReceived('call')->with('search:import');

        $response->assertSessionHas('success');
    }
}
