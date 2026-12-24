<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\MigrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InstallControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Установщик доступен только пока сайт не установлен
        $this->overrideSetting('app_installed', 0);
    }

    public function testMigrationErrorDetailsAreHiddenFromGuest(): void
    {
        $this->overrideSetting('app_installed', 1);
        DB::table('migrations')->where('migration', '2026_12_24_000000_clear_empty_users_apikey')->delete();
        $this->mock(MigrationService::class, static function ($mock): void {
            $mock->shouldReceive('getPendingMigrations')->andReturn(['some_upgrade']);
            $mock->shouldReceive('findFile')->andReturn('some_upgrade.php');
            $mock->shouldReceive('runOne')->andThrow(new \RuntimeException('Host: secret-db'));
        });

        $this->getJson(route('install.migrate-next'))->assertStatus(500)->assertDontSee('secret-db');

        $this->actingAs(User::factory()->create(['level' => User::BOSS]));
        $this->getJson(route('install.migrate-next'))->assertStatus(500)->assertSee('secret-db');
    }

    public function testStaleConfigCacheIsDroppedBeforeChecks(): void
    {
        $cached = $this->app->getCachedConfigPath();
        $this->assertStringContainsString('testing', $cached);

        file_put_contents($cached, '<?php return [];');
        touch($cached, 1);

        try {
            $this->get('/install')->assertRedirect('/install');
            $this->assertFileDoesNotExist($cached);
        } finally {
            @unlink($cached);
        }
    }

    public function testCachesAreResetAfterGuestUpdate(): void
    {
        $this->overrideSetting('app_installed', 1);
        // Все обновления, кроме последнего, уже выполнены
        $names = array_map(static fn (string $file) => basename($file, '.php'), glob(database_path('upgrades/*.php')) ?: []);
        DB::table('migrations')->whereIn('migration', $names)->delete();
        DB::table('migrations')->insert(array_map(static fn (string $name) => ['migration' => $name, 'batch' => 1], array_diff($names, ['2026_12_24_000000_clear_empty_users_apikey'])));
        Cache::forever('stale', 1);

        $this->getJson(route('install.migrate-next'))->assertOk()->assertJsonPath('done', true);

        $this->assertFalse(Cache::has('stale'));
    }

    public function testAccountFormIsShown(): void
    {
        $this->get('/install/account')->assertOk();
    }

    public function testAccountIsForbiddenWhenInstalled(): void
    {
        $this->overrideSetting('app_installed', 1);

        $this->get('/install/account')->assertForbidden();
    }

    public function testInstallerIsClosedForGuestWhenInstalled(): void
    {
        $this->overrideSetting('app_installed', 1);
        $this->markUpgradesDone();

        foreach (['/install', '/install/status', '/install/migrate/next', '/install/seed', '/install/finish'] as $url) {
            $this->get($url)->assertForbidden();
        }

        $this->actingAs(User::factory()->create(['level' => User::BOSS]))
            ->get('/install/status')
            ->assertOk();
    }

    public function testGuestCanRunPendingUpdateButNotSeeConfig(): void
    {
        // Обновление файлов без миграций: вход на сайт может не работать, поэтому миграции доступны
        $this->overrideSetting('app_installed', 1);
        DB::table('migrations')->where('migration', 'like', '2026_12_24_000000%')->delete();

        $this->get('/install')->assertRedirect('/install/status?lang=ru');
        $this->get('/install/status')->assertOk()->assertDontSee('DB_USERNAME');
    }

    public function testBrokenCacheDoesNotOpenInstaller(): void
    {
        $this->overrideSetting('app_installed', 1);

        // Каталог кэша, в который нельзя писать: на его месте файл
        $blocker = tempnam(sys_get_temp_dir(), 'cache');
        config(['cache.default' => 'file', 'cache.stores.file.path' => $blocker . '/cache']);
        Setting::flush();

        try {
            $this->assertSame(1, setting('app_installed'));
            // json: странице ошибки самой нужен кэш
            $this->postJson('/install/account', [
                'login'     => 'intruder',
                'password'  => 'secret123',
                'password2' => 'secret123',
                'email'     => 'intruder@example.com',
            ])->assertForbidden();
            $this->assertDatabaseMissing('users', ['login' => 'intruder']);
        } finally {
            unlink($blocker);
        }
    }

    public function testDefaultAppKeyIsDetected(): void
    {
        $this->assertFalse(isDefaultAppKey());

        config(['app.key' => str_repeat('0', 32)]);
        $this->assertTrue(isDefaultAppKey());
    }

    /**
     * Свежая установка помечает апгрейды выполненными
     */
    private function markUpgradesDone(): void
    {
        foreach (glob(database_path('upgrades/*.php')) ?: [] as $file) {
            DB::table('migrations')->insertOrIgnore(['migration' => pathinfo($file, PATHINFO_FILENAME), 'batch' => 1]);
        }
    }

    public function testCreatesBossAccount(): void
    {
        $response = $this->post('/install/account', [
            'login'     => 'installboss',
            'password'  => 'secret123',
            'password2' => 'secret123',
            'email'     => 'installboss@example.com',
        ]);

        // Язык мастера не теряется по дороге к финалу
        $response->assertRedirect('/install/finish?lang=ru');

        $user = User::query()->where('login', 'installboss')->first();

        $this->assertNotNull($user);
        $this->assertSame(User::BOSS, $user->level);
        $this->assertAuthenticatedAs($user);
    }

    public function testShortLoginFails(): void
    {
        $response = $this->post('/install/account', [
            'login'     => 'ab',
            'password'  => 'secret123',
            'password2' => 'secret123',
            'email'     => 'installboss@example.com',
        ]);

        $this->assertDatabaseMissing('users', ['login' => 'ab']);

        $response->assertSessionHasErrors('login');
    }

    public function testMismatchedPasswordsFail(): void
    {
        $response = $this->post('/install/account', [
            'login'     => 'installboss',
            'password'  => 'secret123',
            'password2' => 'other-password',
            'email'     => 'installboss@example.com',
        ]);

        $this->assertDatabaseMissing('users', ['login' => 'installboss']);

        $response->assertSessionHasErrors('password2');
    }

    public function testDuplicateLoginFails(): void
    {
        User::factory()->create([
            'login'     => 'installboss',
            'email'     => 'taken@example.com',
            'timebonus' => now(),
        ]);

        $response = $this->post('/install/account', [
            'login'     => 'installboss',
            'password'  => 'secret123',
            'password2' => 'secret123',
            'email'     => 'installboss@example.com',
        ]);

        $this->assertDatabaseMissing('users', ['email' => 'installboss@example.com']);

        $response->assertSessionHasErrors('login');
    }

    public function testErrorsAreShownOnFormAfterRedirect(): void
    {
        $response = $this->from('/install/account')
            ->post('/install/account', [
                'login'     => 'ab',
                'password'  => 'secret123',
                'password2' => 'secret123',
                'email'     => 'installboss@example.com',
            ]);

        $response->assertRedirect('/install/account?lang=ru');

        $this->get('/install/account')
            ->assertOk()
            ->assertSee('is-invalid')
            ->assertSee('value="ab"', false);
    }
}
