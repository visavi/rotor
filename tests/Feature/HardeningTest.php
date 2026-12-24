<?php

namespace Tests\Feature;

use App\Models\Banhist;
use App\Models\BlackList;
use App\Models\Comment;
use App\Models\File;
use App\Models\Flood;
use App\Models\Message;
use App\Models\ModuleRegistry;
use App\Models\User;
use App\Rules\EmailRule;
use App\Rules\ImagePixelsRule;
use App\Rules\NotBlacklistedRule;
use App\Rules\TextLengthRule;
use App\Services\CaptchaService;
use App\Services\CommentService;
use App\Services\HtmlRenderer;
use App\Services\UserService;
use App\Support\Registry;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class HardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->overrideSetting('app_installed', 1);
    }

    public function testRecaptchaTokenIsTakenFromSiteAndApiFields(): void
    {
        $token = static fn (array $input): string => CaptchaService::recaptchaToken(Request::create('/', 'POST', $input));

        $this->assertSame('site', $token(['g-recaptcha-response' => 'site', 'protect' => 'api']));
        $this->assertSame('api', $token(['protect' => 'api']));
        $this->assertSame('', $token(['protect' => ['api']]));
    }

    public function testPasswordChangeClosesOtherSessions(): void
    {
        $token = Str::random(32);
        $user = User::factory()->create(['password' => Hash::make('secret123'), 'apikey' => $token]);

        // Другое устройство: сессия помнит отпечаток прежнего пароля
        auth()->login($user);
        $this->get('/users')->assertOk();
        $other = session()->all();

        $this->post('/accounts/editpassword', ['old_password' => 'secret123', 'new_password' => 'newsecret1', 'confirm_password' => 'newsecret1'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('home'));
        $this->assertNotSame($token, User::query()->findOrFail($user->id)->apikey);

        // Сам пользователь остаётся на сайте
        $this->get('/users')->assertOk();
        $this->assertAuthenticated();

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->assertNotEmpty(preg_grep('/^login_web_/', array_keys($other)));
        $this->withSession($other)->get('/users')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function testDailyBonusIsNotGrantedToStaleModel(): void
    {
        $this->overrideSetting('bonusmoney', 100);
        $user = User::factory()->create(['money' => 0, 'timebonus' => null]);
        $parallel = User::query()->findOrFail($user->id);

        $this->assertNotNull($user->gettingBonus());
        $this->assertSame(100, $user->money);
        $this->assertNull($parallel->gettingBonus());
        $this->assertSame(100, (int) $user->fresh()->money);
    }

    public function testReplyToCommentOfOtherTypeIsIgnored(): void
    {
        Relation::morphMap([Comment::$morphName => Comment::class]);
        $record = Comment::factory()->create(['user_id' => User::factory()]);
        $parent = Comment::factory()->create(['relate_type' => 'other', 'relate_id' => $record->id, 'user_id' => User::factory()]);
        $resolve = new \ReflectionMethod(CommentService::class, 'resolveParent');

        $this->assertSame([null, 0, null], $resolve->invoke(app(CommentService::class), $record, $parent->id));

        $parent->update(['relate_type' => Comment::$morphName]);
        $this->assertSame($parent->id, $resolve->invoke(app(CommentService::class), $record, $parent->id)[2]?->id);
    }

    public function testBlacklistedDomainIsNotBypassed(): void
    {
        BlackList::query()->create(['type' => 'domain', 'value' => 'spam.com', 'user_id' => 1]);
        $passes = static fn (string $email): bool => Validator::make(
            ['email' => $email],
            ['email' => [new EmailRule(), new NotBlacklistedRule('domain')]],
        )->passes();

        $this->assertTrue($passes('user@notspam.com'));
        $this->assertTrue($passes('user@mail.example.com'));

        foreach (['user@spam.com', 'user@a.b.spam.com', '"a@b"@spam.com', '"a@b"@example.com', 'user@[127.0.0.1]'] as $email) {
            $this->assertFalse($passes($email), $email);
        }
    }

    public function testUpgradeTagIsNotPath(): void
    {
        $this->actingAs(User::factory()->create(['level' => User::BOSS]));

        foreach (['', 'v14.0.1/../../../../public/uploads', '../x'] as $tag) {
            $this->postJson('/admin/upgrade/apply', ['tag' => $tag])->assertStatus(422);
        }

        $this->assertFalse($this->app->isDownForMaintenance());
    }

    public function testDebugModeIsReportedToAdmin(): void
    {
        $this->actingAs(User::factory()->create(['level' => User::BOSS]));

        config(['app.debug' => true]);
        $this->app['env'] = 'production';
        $this->get('/admin')->assertOk()->assertSee(__('admin.debug_enabled'));

        config(['app.debug' => false]);
        $this->get('/admin')->assertOk()->assertDontSee(__('admin.debug_enabled'));
    }

    public function testMailLinkUsesRequestHostOnlyWithoutAppUrl(): void
    {
        $siteUrl = new \ReflectionMethod(UserService::class, 'siteUrl');

        config(['app.url' => 'http://localhost']);
        $this->assertSame(route('restore', ['token' => 'abc']), $siteUrl->invoke(app(UserService::class), 'restore', 'abc'));

        config(['app.url' => 'https://site.example/']);
        $this->assertSame('https://site.example/restore/abc', $siteUrl->invoke(app(UserService::class), 'restore', 'abc'));
    }

    public function testSearchIndexSkipsHiddenBlock(): void
    {
        $comment = (new Comment())->forceFill(['text' => '<p>Привет</p><div class="hidden"><p>промокод2027</p></div>']);

        $this->assertSame('Привет', $comment->buildSearchText());
    }

    public function testLongHiddenBlockKeepsTheRest(): void
    {
        $html = '<p>До</p><div class="hidden">' . str_repeat('<p>Секрет</p>', 15000) . '</div><p>После</p>';

        $this->assertSame('<p>До</p><p>После</p>', HtmlRenderer::replaceHidden($html));
    }

    public function testForeignAppUrlIsReported(): void
    {
        $this->actingAs(User::factory()->create(['level' => User::BOSS]));
        $warning = __('admin.foreign_app_url', ['url' => 'https://other.example']);

        config(['app.url' => 'https://other.example']);
        $this->get('/admin')->assertOk()->assertSee($warning);

        config(['app.url' => 'http://www.' . request()->getHost()]);
        $this->get('/admin')->assertOk()->assertDontSee('APP_URL (');
    }

    public function testOgImageSkipsHiddenBlock(): void
    {
        $file = static fn (string $path): File => (new File())->forceFill(['path' => $path, 'extension' => 'jpg', 'type' => 'image']);
        $comment = (new Comment())->forceFill(['text' => '<div class="hidden"><img src="/uploads/secret.jpg"></div><p>Текст</p>']);

        $comment->setRelation('files', new Collection([$file('/uploads/secret.jpg')]));
        $this->assertSame('', $comment->getOgImage());

        $comment->setRelation('files', new Collection([$file('/uploads/secret.jpg'), $file('/uploads/open.jpg')]));
        $this->assertStringContainsString('open.jpg', $comment->getOgImage());
    }

    public function testBanWithoutTermIsVisibleAndLiftedByAdmin(): void
    {
        $user = User::factory()->create(['level' => User::BANNED, 'timeban' => null]);
        $this->actingAs(User::factory()->create(['level' => User::BOSS]));

        $this->get('/admin/banlists')->assertOk()->assertSee($user->login);
        $this->get('/admin/bans/edit?user=' . $user->login)->assertOk()->assertSee(__('users.ban_permanent'));
        $this->get('/admin/bans/change?user=' . $user->login)->assertOk();
        $this->post('/admin/bans/unban', ['user' => $user->login])->assertSessionHas('success');

        $this->assertDatabaseHas('users', ['id' => $user->id, 'level' => User::USER]);
    }

    public function testFloodCountsRecordsSeparately(): void
    {
        $page = function (string $uri, string $path): string {
            $route = (new RoutingRoute('POST', $uri, static fn () => ''))->bind($request = Request::create($path, 'POST'));
            $request->setRouteResolver(static fn () => $route);
            $this->app->instance('request', $request);

            return (new \ReflectionMethod(Flood::class, 'getPage'))->invoke(new Flood());
        };

        $this->assertSame('/topics/1/create', $page('topics/{id}/create', '/topics/1/create'));
        $this->assertSame('/topics/2/create', $page('topics/{id}/create', '/topics/2/create'));
        // Ведущий ноль — та же запись, другой получатель — то же действие
        $this->assertSame('/topics/1/create', $page('topics/{id}/create', '/topics/01/create'));
        $this->assertSame($page('messages/{login}', '/messages/one'), $page('messages/{login}', '/messages/two'));
    }

    public function testLoginCaptchaIsNotBypassedByEncodedPath(): void
    {
        User::factory()->create(['login' => 'victim']);

        $this->post('/login', ['login' => 'victim', 'password' => 'wrong'])->assertSessionHas('danger');
        $this->post('/%6cogin', ['login' => 'victim', 'password' => 'password'])->assertSessionHasErrors('protect');
        $this->assertGuest();
    }

    public function testLayoutPageDoesNotIncludeItself(): void
    {
        $this->get('/pages/layout')->assertNotFound();
        $this->get('/files//layout')->assertNotFound();
    }

    public function testInternalErrorTextIsHidden(): void
    {
        config(['app.debug' => false]);
        Route::get('/test-internal', static fn () => throw new RuntimeException('SQL secret'));
        Route::get('/test-abort', static fn () => abort(500, 'Понятный текст'));

        $this->get('/test-internal')->assertStatus(500)->assertDontSee('SQL secret')->assertSee(__('errors.server_error'));
        $this->get('/test-abort')->assertStatus(500)->assertSee('Понятный текст');
    }

    public function testMentionsAreLimited(): void
    {
        $users = User::factory()->count(12)->create(['notify_mention' => true]);
        $text = $users->map(static fn (User $user) => '<a class="user" href="/users/' . $user->login . '">@' . $user->login . '</a>')->implode(' ');

        sendNotify($text, '/', 'Тема', [], User::factory()->create());

        $this->assertDatabaseCount('messages', 10);
    }

    public function testUserImageAlwaysOpensAsImage(): void
    {
        // По адресу .php и .html Fancybox открывал чужую страницу фреймом
        $this->assertStringContainsString(
            'data-type="image"',
            (string) renderHtml('<img class="image" src="https://evil.example/photo.php" alt="">', 'comments')
        );
    }

    public function testTextSizeIsLimitedWithMarkup(): void
    {
        $rule = ['text' => [new TextLengthRule(1, 1000)]];

        $this->assertTrue(Validator::make(['text' => str_repeat('<b></b>', 10000) . 'текст'], $rule)->fails());
        $this->assertTrue(Validator::make(['text' => '<p>текст</p>'], $rule)->passes());
    }

    public function testImageBombIsRejected(): void
    {
        $rule = ['file' => [new ImagePixelsRule()]];

        // Размер читается из заголовка png, содержимое не важно
        $png = "\x89PNG\r\n\x1a\n" . pack('N', 13) . 'IHDR' . pack('NN', 20000, 20000) . "\x08\x02\x00\x00\x00" . pack('N', 0);

        $this->assertTrue(Validator::make(['file' => UploadedFile::fake()->createWithContent('bomb.png', $png)], $rule)->fails());
        $this->assertTrue(Validator::make(['file' => UploadedFile::fake()->image('photo.png', 300, 300)], $rule)->passes());

        // Один кадр gif 5000×5000 проходит, пять — уже нет
        $frame = "\x21\xF9\x04\x00\x0A\x00\x00\x00\x2C\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x44\x01\x00";
        $gif = static fn (int $frames) => 'GIF89a' . pack('vv', 5000, 5000) . "\x80\x00\x00\x00\x00\x00\xFF\xFF\xFF" . str_repeat($frame, $frames) . "\x3B";

        $this->assertTrue(Validator::make(['file' => UploadedFile::fake()->createWithContent('one.gif', $gif(1))], $rule)->passes());
        $this->assertTrue(Validator::make(['file' => UploadedFile::fake()->createWithContent('many.gif', $gif(5))], $rule)->fails());
    }

    public function testBanWithoutTermIsKept(): void
    {
        $user = User::factory()->create(['level' => User::BANNED, 'timeban' => null]);

        $this->actingAs($user)->get('/ban')->assertOk()->assertSee(__('users.ban_permanent'));
        $this->assertSame(User::BANNED, $user->fresh()->level);
    }

    public function testStaffCannotDeleteFilesOfForeignMessages(): void
    {
        $author = User::factory()->create();
        $file = File::factory()->create(['relate_type' => Message::$morphName, 'relate_id' => 1, 'user_id' => $author->id]);
        $payload = ['type' => Message::$morphName, 'id' => $file->id];

        $this->actingAs(User::factory()->boss()->create())->postJson('/ajax/file/delete', $payload)->assertForbidden();
        $this->postJson('/ajax/file/sort', ['type' => Message::$morphName, 'sort' => (string) $file->id])->assertForbidden();
        $this->assertModelExists($file);

        $this->actingAs($author)->postJson('/ajax/file/delete', $payload)->assertOk();
        $this->assertModelMissing($file);
    }

    public function testBanKeepsEmailUnconfirmed(): void
    {
        $this->overrideSetting('email_mode', UserService::EMAIL_CONFIRM);

        $pended = User::factory()->create(['level' => User::BANNED, 'timeban' => now()->subMinute(), 'confirm_token' => Str::random(32)]);
        $this->actingAs($pended)->get('/ban')->assertRedirect();
        $this->assertSame(User::PENDED, $pended->fresh()->level);

        // Снятие бана администрацией — так же
        $pended->update(['level' => User::BANNED, 'timeban' => now()->addDay()]);
        $this->actingAs(User::factory()->boss()->create())
            ->post('/admin/bans/unban?user=' . $pended->login)
            ->assertRedirect();
        $this->assertSame(User::PENDED, $pended->fresh()->level);

        $confirmed = User::factory()->create(['level' => User::BANNED, 'timeban' => now()->subMinute(), 'confirm_token' => null]);
        $this->actingAs($confirmed)->get('/ban')->assertRedirect();
        $this->assertSame(User::USER, $confirmed->fresh()->level);
    }

    public function testActivatedUsersLoseConfirmToken(): void
    {
        // Иначе после бана активный аккаунт стал бы ожидающим и удалился через сутки
        $this->overrideSetting('email_mode', UserService::EMAIL_REQUIRED);
        $user = User::factory()->create(['level' => User::PENDED, 'confirm_token' => 'pended']);
        $this->artisan('delete:pending')->assertSuccessful();
        $this->assertSame([User::USER, null], [$user->fresh()->level, $user->fresh()->confirm_token]);

        $stale = User::factory()->create(['confirm_token' => 'stale']);
        $pended = User::factory()->create(['level' => User::PENDED, 'confirm_token' => 'fresh']);
        (require base_path('database/upgrades/2026_12_25_000000_clear_stale_users_confirm_token.php'))->up();
        $this->assertNull($stale->fresh()->confirm_token);
        $this->assertSame('fresh', $pended->fresh()->confirm_token);
    }

    public function testRegistryHomepageIsHttpOnly(): void
    {
        ModuleRegistry::query()->delete();
        ModuleRegistry::factory()->create(['url' => 'https://registry.example.com/m.json', 'active' => true, 'cached_at' => now(), 'cached_data' => ['modules' => [
            ['module' => 'Evil', 'homepage' => 'javascript:alert(1)'],
            ['module' => 'EvilVersion', 'versions' => [['version' => '1.0.0', 'homepage' => 'javascript:alert(1)']]],
            ['module' => 'Good', 'homepage' => 'https://example.com'],
        ]]]);

        $modules = ModuleRegistry::getAvailableModules();

        $this->assertArrayNotHasKey('homepage', $modules['Evil']);
        $this->assertArrayNotHasKey('homepage', $modules['EvilVersion']);
        $this->assertSame('https://example.com', $modules['Good']['homepage']);
    }

    public function testPendedUserSurvivesCleanupAfterBan(): void
    {
        $this->overrideSetting('email_mode', UserService::EMAIL_CONFIRM);
        $attributes = ['level' => User::PENDED, 'confirm_token' => 'token', 'created_at' => now()->subDays(3)];

        $banned = User::factory()->create($attributes);
        Banhist::factory()->create(['user_id' => $banned->id]);
        $abandoned = User::factory()->create($attributes);

        $this->artisan('delete:pending')->assertSuccessful();

        $this->assertModelExists($banned);
        $this->assertModelMissing($abandoned);
    }

    public function testLiftedBanClearsTokenWithoutConfirmation(): void
    {
        // Иначе после возврата режима подтверждения следующий бан сделал бы активный аккаунт ожидающим
        $this->overrideSetting('email_mode', UserService::EMAIL_REQUIRED);
        $user = User::factory()->create(['level' => User::BANNED, 'timeban' => now()->subMinute(), 'confirm_token' => 'token']);

        $this->actingAs($user)->get('/ban')->assertRedirect();

        $this->assertSame([User::USER, null], [$user->fresh()->level, $user->fresh()->confirm_token]);
    }

    public function testBrokenRegistryDoesNotBreakAdmin(): void
    {
        ModuleRegistry::query()->delete();
        $registry = ModuleRegistry::factory()->create(['url' => 'https://registry.example.com/m.json', 'active' => true, 'cached_at' => now(), 'cached_data' => [
            'name'    => ['x'],
            'modules' => [
                'boom',
                ['module' => ['x']],
                ['module' => 'Broken', 'versions' => 'boom'],
                ['module' => 'NoVersion', 'versions' => ['boom', ['requires' => '1.0'], ['name' => 'x']]],
                ['module' => 'Good', 'name' => ['x'], 'description' => ['x'], 'versions' => [
                    ['version' => '1.0.0', 'requires' => ['x'], 'released_at' => ['x']],
                    ['version' => '1.1.0', 'changelog' => ['x']],
                ]],
            ],
        ]]);
        $boss = User::factory()->create(['level' => User::BOSS]);

        foreach (['/admin/modules', '/admin/modules/marketplace', '/admin/registries'] as $url) {
            $this->actingAs($boss)->get($url)->assertOk();
        }

        $this->assertSame('1.1.0', ModuleRegistry::getAvailableModules()['Good']['version']);

        // Список модулей не массивом ронял саму страницу реестров
        $registry->update(['cached_data' => ['modules' => 'boom']]);
        $this->actingAs($boss)->get('/admin/registries')->assertOk();
        $this->actingAs($boss)->get('/admin/modules')->assertOk();
    }

    public function testComplaintPageIsAlwaysNumber(): void
    {
        // Модули приписывают страницу к ссылке на запись: массив ронял жалобу с 500
        $pages = [];
        Registry::complaint('fake', static function (int $id, mixed $page) use (&$pages): array {
            $pages[] = $page;

            return ['model' => null, 'path' => null];
        });
        $this->actingAs(User::factory()->create());

        foreach ([['x'], str_repeat('9', 300), 'abc', '-5', '3', null] as $page) {
            $this->postJson('/ajax/complaint', ['type' => 'fake', 'id' => 1, 'page' => $page])->assertNotFound();
        }

        unset(Registry::$complaintTypes['fake']);

        $this->assertSame([1, PHP_INT_MAX, 1, 1, 3, 1], $pages);
    }
}
