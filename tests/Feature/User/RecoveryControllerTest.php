<?php

namespace Tests\Feature\User;

use App\Models\PasswordReset;
use App\Models\User;
use App\Services\MailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class RecoveryControllerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->overrideSetting('app_installed', 1);
        $this->overrideSetting('captcha_type', 'disable');

        Mail::fake();
    }

    public function testRecoverySendsLink(): void
    {
        User::factory()->create(['login' => 'forgetful', 'email' => 'forgetful@example.com']);

        $this->post('/recovery', ['user' => 'forgetful'])
            ->assertRedirect('/')
            ->assertSessionHas('success');

        $this->assertDatabaseHas('password_resets', ['email' => 'forgetful@example.com']);
    }

    public function testUnknownUserIsFieldError(): void
    {
        // Раньше вместо формы с ошибкой открывалась отдельная страница
        $this->from('/recovery')
            ->post('/recovery', ['user' => 'nobody'])
            ->assertRedirect('/recovery')
            ->assertSessionHasErrors(['user' => __('validator.user')]);
    }

    public function testUserWithoutEmailFails(): void
    {
        User::factory()->create(['login' => 'no_mail', 'email' => null]);

        $this->post('/recovery', ['user' => 'no_mail'])
            ->assertSessionHasErrors(['user' => __('users.email_not_attached')]);
    }

    public function testRepeatWithinHourFails(): void
    {
        User::factory()->create(['login' => 'forgetful', 'email' => 'forgetful@example.com']);

        PasswordReset::factory()->create([
            'email'      => 'forgetful@example.com',
            'token'      => 'existing-token',
            'created_at' => now(),
        ]);

        $this->post('/recovery', ['user' => 'forgetful'])
            ->assertSessionHasErrors(['user' => __('mails.password_recovery_time')]);

        $this->assertDatabaseCount('password_resets', 1);
    }

    public function testAuthorizedUserIsRedirectedFromForm(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/recovery')
            ->assertRedirect('/');
    }

    public function testAuthorizedUserCannotSendRecovery(): void
    {
        $this->actingAs(User::factory()->create())
            ->post('/recovery', ['user' => 'someone'])
            ->assertForbidden()
            ->assertSee(__('main.already_authorized'));

        $this->assertDatabaseCount('password_resets', 0);
    }

    public function testLinkInMailUsesAppUrlNotHostHeader(): void
    {
        config(['app.url' => 'https://site.example']);
        User::factory()->create(['login' => 'forgetful', 'email' => 'forgetful@example.com']);

        $this->mock(MailService::class)
            ->shouldReceive('queue')
            ->once()
            ->withArgs(static fn (string $view, array $data) => str_starts_with($data['resetUrl'], 'https://site.example/restore/'));

        $this->post('http://evil.example/recovery', ['user' => 'forgetful'])->assertSessionHas('success');
    }

    public function testOpeningLinkDoesNotChangePassword(): void
    {
        $user = User::factory()->create(['email' => 'forgetful@example.com']);
        PasswordReset::factory()->create(['email' => $user->email, 'token' => 'token', 'created_at' => now()]);

        // Ссылку открывают почтовые фильтры: пароль меняет только кнопка
        $this->get('/restore/token')->assertOk()->assertSee(__('mails.restore_confirm'));
        $this->assertGuest();
        $this->assertSame($user->password, $user->fresh()->password);

        $this->post('/restore/token')->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->assertNotSame($user->password, $user->fresh()->password);
        $this->assertDatabaseCount('password_resets', 0);
    }

    public function testExpiredTokenIsNotFound(): void
    {
        PasswordReset::factory()->create(['token' => 'token', 'created_at' => now()->subHours(2)]);

        $this->get('/restore/token')->assertNotFound();
        $this->post('/restore/token')->assertNotFound();
    }

    public function testAuthorizedUserCannotRestore(): void
    {
        // Раньше вместо текста выводился ключ mails.already_authorized
        $this->actingAs(User::factory()->create())
            ->get('/restore/token')
            ->assertRedirect('/')
            ->assertSessionHas('danger', 'Вы уже авторизованы!');
    }
}
