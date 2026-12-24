<?php

namespace Tests\Feature\Api;

use App\Models\BlackList;
use App\Models\PasswordReset;
use App\Models\User;
use App\Services\CaptchaService;
use App\Services\UserService;
use App\Support\Registry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Validator;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->overrideSetting('app_installed', 1);
        $this->overrideSetting('openreg', 1);
        $this->overrideSetting('email_mode', UserService::EMAIL_REQUIRED);
        $this->overrideSetting('captcha_type', 'graphical');
    }

    public function testLoginNeedsCaptchaAfterFailures(): void
    {
        $this->overrideSetting('captcha_type', 'graphical');
        $user = User::factory()->create(['password' => Hash::make('secret123')]);
        // Подбор с разных адресов: лимит маршрута считает попытки одного адреса и его не видит
        $this->withoutMiddleware(ThrottleRequests::class);
        $attempt = fn (array $data) => $this->postJson('/api/auth', $data);

        for ($i = 1; $i <= 10; $i++) {
            $attempt(['login' => $user->login, 'password' => 'wrong'])->assertUnauthorized();
        }

        $attempt(['login' => $user->login, 'password' => 'secret123'])
            ->assertStatus(422)->assertJsonValidationErrors('protect');

        // По ответу для почты нельзя узнать, что она от этого логина
        $attempt(['login' => $user->email, 'password' => 'wrong'])->assertUnauthorized();

        // Владелец не заблокирован: с капчей вход работает
        $attempt(['login' => $user->login, 'password' => 'secret123'] + $this->captcha())
            ->assertOk()->assertJsonStructure(['token']);

        $other = User::factory()->create(['password' => Hash::make('secret123')]);
        $attempt(['login' => $other->login, 'password' => 'secret123'])->assertOk();
    }

    public function testCaptchaChallengeIsIssued(): void
    {
        $response = $this->getJson('/api/captcha')
            ->assertOk()
            ->assertJsonPath('type', 'graphical')
            ->assertJsonStructure(['type', 'key', 'image', 'expires_in']);

        $this->assertStringStartsWith('data:image/png;base64,', $response->json('image'));
        $this->assertNotNull(Cache::get(CaptchaService::CACHE_PREFIX . $response->json('key')));
    }

    public function testRegisterCreatesUserAndReturnsToken(): void
    {
        $response = $this->postJson('/api/register', $this->payload())
            ->assertStatus(201)
            ->assertJsonPath('pending', false)
            ->assertJsonPath('user.login', 'newuser');

        $user = User::query()->where('login', 'newuser')->first();

        $this->assertNotNull($user);
        $this->assertSame(User::USER, $user->level);
        $this->assertSame($user->apikey, $response->json('token'));
        // Приветственное уведомление в приват, как и на сайте
        $this->assertSame(1, $user->getCountMessages());
    }

    public function testRegisterIgnoresGender(): void
    {
        // Пол при регистрации не спрашивается, как и на сайте: его указывают потом в анкете.
        // Старое приложение, которое присылает пол, не получает ошибку
        $this->postJson('/api/register', ['gender' => User::MALE] + $this->payload())
            ->assertStatus(201)
            ->assertJsonPath('user.gender', null);

        $this->assertNull(User::query()->where('login', 'newuser')->value('gender'));
    }

    public function testRegisterRunsModuleHooksLikeSite(): void
    {
        $validate = Registry::$onRegisterValidate;
        $save = Registry::$onRegisterSave;
        $saved = null;

        // Раньше регистрация через API хуки модулей пропускала
        Registry::$onRegisterValidate = [static function (Request $request, Validator $validator): void {
            if (! $request->filled('invite')) {
                $validator->errors()->add('invite', 'Нужен код приглашения');
            }
        }];
        Registry::$onRegisterSave = [static function (User $user) use (&$saved): void {
            $saved = $user->login;
        }];

        try {
            $this->postJson('/api/register', $this->payload())
                ->assertStatus(422)
                ->assertJsonValidationErrors(['invite' => 'Нужен код приглашения']);

            $this->postJson('/api/register', $this->payload() + ['invite' => 'code'])
                ->assertStatus(201);
        } finally {
            Registry::$onRegisterValidate = $validate;
            Registry::$onRegisterSave = $save;
        }

        $this->assertSame('newuser', $saved);
    }

    public function testRegisterMarksAccountPendingWithConfirmation(): void
    {
        $this->overrideSetting('email_mode', UserService::EMAIL_CONFIRM);

        $this->postJson('/api/register', $this->payload())
            ->assertStatus(201)
            ->assertJsonPath('pending', true);

        $this->assertSame(User::PENDED, User::query()->where('login', 'newuser')->value('level'));
    }

    public function testCaptchaIsRequired(): void
    {
        $payload = $this->payload();
        $payload['protect'] = 'wrong';

        $this->postJson('/api/register', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('protect');
    }

    public function testArrayCaptchaIsRejected(): void
    {
        $payload = $this->payload();
        $payload['protect'] = [$payload['protect']];

        $this->postJson('/api/register', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('protect');

        $payload = $this->payload();
        $payload['captcha_key'] = [$payload['captcha_key']];

        $this->postJson('/api/register', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('protect');
    }

    public function testCaptchaKeyIsSingleUse(): void
    {
        $payload = $this->payload();

        $this->postJson('/api/register', $payload)->assertStatus(201);

        // Тот же ключ второй раз не проходит — иначе им регистрировали бы пачками
        $payload['login'] = 'seconduser';
        $payload['email'] = 'second@example.com';

        $this->postJson('/api/register', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('protect');
    }

    public function testRegisterIsClosedWhenDisabled(): void
    {
        $this->overrideSetting('openreg', 0);

        $this->postJson('/api/register', $this->payload())->assertStatus(403);
    }

    public function testBlacklistedLoginIsRejected(): void
    {
        BlackList::factory()->create(['type' => 'login', 'value' => 'newuser', 'user_id' => 0, 'created_at' => now()]);

        $this->postJson('/api/register', $this->payload())
            ->assertStatus(422)
            ->assertJsonValidationErrors('login');
    }

    public function testRecoverySendsResetLink(): void
    {
        $user = User::factory()->create();

        $this->postJson('/api/recovery', ['user' => $user->login] + $this->captcha())
            ->assertOk()
            ->assertJsonStructure(['message']);

        $this->assertDatabaseHas('password_resets', ['email' => $user->email]);
    }

    public function testRecoveryIsNotRepeatedWithinHour(): void
    {
        $user = User::factory()->create();

        PasswordReset::factory()->create([
            'email'      => $user->email,
            'token'      => 'token',
            'created_at' => now(),
        ]);

        $this->postJson('/api/recovery', ['user' => $user->login] + $this->captcha())
            ->assertStatus(422)
            ->assertJsonValidationErrors('user');
    }

    public function testRecoveryWithoutEmail(): void
    {
        $user = User::factory()->create(['email' => null]);

        $this->postJson('/api/recovery', ['user' => $user->login] + $this->captcha())
            ->assertStatus(422)
            ->assertJsonValidationErrors('user');

        $this->assertDatabaseCount('password_resets', 0);
    }

    public function testRegisterWithoutEmailWhenOptional(): void
    {
        $this->overrideSetting('email_mode', UserService::EMAIL_OPTIONAL);

        $payload = $this->payload();
        $payload['email'] = '';

        $this->postJson('/api/register', $payload)->assertCreated();

        $this->assertNull(User::query()->where('login', 'newuser')->value('email'));
    }

    public function testRecoveryForUnknownUser(): void
    {
        $this->postJson('/api/recovery', ['user' => 'nobody'] + $this->captcha())
            ->assertStatus(422)
            ->assertJsonValidationErrors('user');
    }

    /**
     * Разгаданная капча: ключ и ответ вместо картинки
     */
    private function captcha(): array
    {
        $key = 'captchakey';
        Cache::put(CaptchaService::CACHE_PREFIX . $key, 'abc12', CaptchaService::LIFETIME);

        return ['captcha_key' => $key, 'protect' => 'abc12'];
    }

    private function payload(): array
    {
        return [
            'login'     => 'newuser',
            'password'  => 'secret123',
            'password2' => 'secret123',
            'email'     => 'newuser@example.com',
        ] + $this->captcha();
    }
}
