<?php

namespace Tests\Feature\Admin;

use App\Jobs\FetchRegistryJob;
use App\Models\ModuleRegistry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ModuleRegistryControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $boss;

    private int $baseCount;

    protected function setUp(): void
    {
        parent::setUp();

        $this->overrideSetting('app_installed', 1);

        // Реестры лежат в группе check.admin:boss (routes/admin.php:147)
        $this->boss = User::factory()->boss()->create(['login' => 'boss_registry']);

        // Реестры приходят из сидера, считаем прирост относительно базы
        $this->baseCount = ModuleRegistry::query()->count();
    }

    public function testHttpRegistryIsRejected(): void
    {
        Http::fake();

        $this->actingAs($this->boss)
            ->post(route('admin.registries.store'), ['url' => 'http://registry.example.com/modules.json'])
            ->assertSessionHas('danger', __('admin.registries.invalid_url'));
        $this->assertDatabaseMissing('module_registries', ['url' => 'http://registry.example.com/modules.json']);

        // Добавленный до обновления остаётся в списке, но не опрашивается
        $registry = ModuleRegistry::factory()->create(['url' => 'http://old.example.com/modules.json']);
        $registry->fetch(force: true);

        $this->assertTrue($registry->fetchFailed);
        Http::assertNothingSent();
    }

    public function testIndexShowsRegistries(): void
    {
        ModuleRegistry::factory()->create([
            'url'        => 'https://registry.example.com/modules.json',
            'created_at' => now(),
        ]);

        $this->actingAs($this->boss)
            ->get(route('admin.registries.index'))
            ->assertOk()
            ->assertSee('registry.example.com');
    }

    public function testStoreWithInvalidUrlFails(): void
    {
        $response = $this->actingAs($this->boss)
            ->post(route('admin.registries.store'), ['url' => 'не-адрес']);

        $response->assertRedirect(route('admin.registries.index'));

        $this->assertSame($this->baseCount, ModuleRegistry::query()->count());

        $response->assertSessionHas('danger');
    }

    public function testStoreWithDuplicateUrlFails(): void
    {
        ModuleRegistry::factory()->create([
            'url'        => 'https://registry.example.com/modules.json',
            'created_at' => now(),
        ]);

        $response = $this->actingAs($this->boss)
            ->post(route('admin.registries.store'), [
                'url' => 'https://registry.example.com/modules.json',
            ]);

        $this->assertSame($this->baseCount + 1, ModuleRegistry::query()->count());

        $response->assertSessionHas('danger');
    }

    public function testStoreWithUnreachableUrlReportsFailure(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        $response = $this->actingAs($this->boss)
            ->post(route('admin.registries.store'), [
                'url' => 'https://registry.example.com/modules.json',
            ]);

        $this->assertSame($this->baseCount + 1, ModuleRegistry::query()->count());

        $response->assertSessionHas('danger');
    }

    public function testDestroyRegistry(): void
    {
        $registry = ModuleRegistry::factory()->create([
            'url'        => 'https://registry.example.com/modules.json',
            'created_at' => now(),
        ]);

        $response = $this->actingAs($this->boss)
            ->delete(route('admin.registries.destroy', $registry->id));

        $response->assertRedirect(route('admin.registries.index'));

        $this->assertDatabaseMissing('module_registries', ['id' => $registry->id]);

        $response->assertSessionHas('success');
    }

    public function testRefreshQueuesJobWhenQueueConfigured(): void
    {
        Queue::fake();
        config(['queue.default' => 'database']);

        $registry = ModuleRegistry::factory()->create([
            'url'        => 'https://registry.example.com/modules.json',
            'created_at' => now(),
        ]);

        $this->actingAs($this->boss)
            ->post(route('admin.registries.refresh', $registry->id))
            ->assertRedirect(route('admin.registries.index'))
            ->assertSessionHas('success');

        Queue::assertPushed(FetchRegistryJob::class, static fn (FetchRegistryJob $job) => $job->registryId === $registry->id);
    }

    public function testRefreshFetchesInlineWithoutQueue(): void
    {
        config(['queue.default' => 'sync']);

        Http::fake([
            '*' => Http::response(['name' => 'Тестовый реестр', 'modules' => []]),
        ]);

        $registry = ModuleRegistry::factory()->create([
            'url'        => 'https://registry.example.com/modules.json',
            'created_at' => now(),
        ]);

        $this->actingAs($this->boss)
            ->post(route('admin.registries.refresh', $registry->id))
            ->assertRedirect(route('admin.registries.index'))
            ->assertSessionHas('success');

        $registry->refresh();
        self::assertSame('Тестовый реестр', $registry->name);
    }

    public function testToggleRegistry(): void
    {
        $registry = ModuleRegistry::factory()->create([
            'url'        => 'https://registry.example.com/modules.json',
            'active'     => 1,
            'created_at' => now(),
        ]);

        $this->actingAs($this->boss)
            ->post(route('admin.registries.toggle', $registry->id));

        $registry->refresh();
        $this->assertFalse((bool) $registry->active);
    }

    public function testStoreWithEmptyUrlFails(): void
    {
        // Пустое поле приходит null (ConvertEmptyStringsToNull), раньше trim(null) давал 500
        $response = $this->actingAs($this->boss)
            ->post(route('admin.registries.store'), ['url' => '']);

        $response->assertRedirect(route('admin.registries.index'));
        $response->assertSessionHas('danger');

        $this->assertSame($this->baseCount, ModuleRegistry::query()->count());
    }
}
