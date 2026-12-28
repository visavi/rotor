<?php

namespace Tests\Feature\User;

use App\Http\Requests\User\StatusRequest;
use App\Models\BlackList;
use App\Models\EmailChange;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AccountControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->overrideSetting('app_installed', 1);

        Mail::fake();

        $this->user = User::factory()->create([
            'login'    => 'account_user',
            'email'    => 'account@example.com',
            'password' => Hash::make('secret123'),
            'point'    => 5000,
            'money'    => 50000,
            // Иначе User::gettingBonus() начислит ежедневный бонус и собьёт баланс
            'timebonus' => now(),
        ]);
    }

    public function testChangeMailCreatesRequest(): void
    {
        $response = $this->actingAs($this->user)
            ->post('/accounts/changemail', [
                'email'    => 'new-account@example.com',
                'password' => 'secret123',
            ]);

        $response->assertRedirect('settings#tab-account');

        $this->assertDatabaseHas('email_changes', [
            'user_id' => $this->user->id,
            'email'   => 'new-account@example.com',
        ]);

        $response->assertSessionHas('success');
    }

    public function testArrayFieldsFailValidation(): void
    {
        $this->actingAs($this->user)
            ->post('/accounts/changemail', ['email' => ['new-account@example.com'], 'password' => ['secret123']])
            ->assertSessionHasErrors(['email', 'password']);

        $this->actingAs($this->user)
            ->post('/accounts/editpassword', [
                'old_password'     => ['secret123'],
                'new_password'     => ['new_secret'],
                'confirm_password' => ['new_secret'],
            ])
            ->assertSessionHasErrors(['old_password', 'new_password']);

        $this->assertDatabaseCount('email_changes', 0);
        $this->assertTrue(Hash::check('secret123', (string) $this->user->fresh()?->password));
    }

    public function testChangeMailWithWrongPasswordFails(): void
    {
        $response = $this->actingAs($this->user)
            ->post('/accounts/changemail', [
                'email'    => 'new-account@example.com',
                'password' => 'wrong-password',
            ]);

        $this->assertDatabaseCount('email_changes', 0);

        $response->assertSessionHasErrors('password');
    }

    public function testChangeMailToExistingEmailFails(): void
    {
        User::factory()->create([
            'login' => 'other_user',
            'email' => 'taken@example.com',
        ]);

        $response = $this->actingAs($this->user)
            ->post('/accounts/changemail', [
                'email'    => 'taken@example.com',
                'password' => 'secret123',
            ]);

        $this->assertDatabaseCount('email_changes', 0);

        $response->assertSessionHasErrors('email');
    }

    public function testChangeMailToOwnEmailSaysItIsTheSame(): void
    {
        $this->actingAs($this->user)
            ->post('/accounts/changemail', [
                'email'    => 'ACCOUNT@example.com',
                'password' => 'secret123',
            ])
            ->assertRedirect('settings#tab-account')
            ->assertSessionHasErrors(['email' => __('users.email_different')]);

        // Свой адрес — не «занят другим»
        $this->assertNotContains(__('users.email_already_exists'), session('errors')->get('email'));
    }

    public function testChangeMailToBlacklistedEmailFails(): void
    {
        BlackList::factory()->create([
            'type'       => 'email',
            'value'      => 'spam@example.com',
            'user_id'    => $this->user->id,
            'created_at' => now(),
        ]);

        $response = $this->actingAs($this->user)
            ->post('/accounts/changemail', [
                'email'    => 'spam@example.com',
                'password' => 'secret123',
            ]);

        $this->assertDatabaseCount('email_changes', 0);

        $response->assertSessionHasErrors('email');
    }

    public function testChangeMailKeepsInputOnError(): void
    {
        $response = $this->actingAs($this->user)
            ->post('/accounts/changemail', [
                'email'    => 'new-account@example.com',
                'password' => 'wrong-password',
            ]);

        $response->assertSessionHasInput('email', 'new-account@example.com');
    }

    public function testEditMailAppliesChange(): void
    {
        EmailChange::factory()->create([
            'user_id'    => $this->user->id,
            'email'      => 'new-account@example.com',
            'token'      => 'token-for-test',
            'created_at' => now(),
        ]);

        $response = $this->actingAs($this->user)
            ->get('/accounts/editmail/token-for-test');

        $response->assertRedirect('settings#tab-account');

        $this->user->refresh();
        $this->assertSame('new-account@example.com', $this->user->email);

        $this->assertDatabaseCount('email_changes', 0);

        $response->assertSessionHas('success');
    }

    public function testEditStatus(): void
    {
        $moneyBefore = $this->user->money;

        $response = $this->actingAs($this->user)
            ->post('/accounts/editstatus', ['status' => 'Тестовый']);

        $response->assertRedirect('settings#tab-appearance');

        $this->user->refresh();

        $this->assertSame('Тестовый', $this->user->status);
        $this->assertSame($moneyBefore - (int) setting('editstatusmoney'), $this->user->money);

        $response->assertSessionHas('success');
    }

    public function testEditStatusOfBannedUserFails(): void
    {
        // Раньше проверка смотрела на несуществующий атрибут ban и пропускала всех
        $this->user->update(['level' => User::BANNED, 'timeban' => now()->addDay()]);

        // До формы такого не пустит CheckUserState — проверяем сам запрос
        $this->actingAs($this->user);

        $request = StatusRequest::create('/accounts/editstatus', 'POST', ['status' => 'Тестовый'])
            ->setContainer(app())
            ->setRedirector(app('redirect'));

        try {
            $request->validateResolved();
            $this->fail('Забаненный сменил статус');
        } catch (ValidationException $e) {
            $this->assertSame(__('users.status_changed_not_ban'), $e->validator->errors()->first('status'));
        }
    }

    public function testEditStatusWithoutEnoughPointsFails(): void
    {
        $this->user->update(['point' => 0]);

        $response = $this->actingAs($this->user)
            ->post('/accounts/editstatus', ['status' => 'Тестовый']);

        $this->user->refresh();
        $this->assertNull($this->user->status);

        $response->assertSessionHasErrors('status');
    }

    public function testEditStatusWithoutEnoughMoneyFails(): void
    {
        $this->user->update(['money' => 0]);

        $response = $this->actingAs($this->user)
            ->post('/accounts/editstatus', ['status' => 'Тестовый']);

        $this->user->refresh();
        $this->assertNull($this->user->status);

        $response->assertSessionHasErrors('status');
    }

    public function testEditStatusWithSpentBalanceFails(): void
    {
        // Проверка запроса видит баланс начала запроса, а параллельный запрос его уже потратил:
        // списание по старому балансу уводило в минус
        $this->actingAs($this->user);
        User::query()->whereKey($this->user->id)->update(['money' => 0]);

        $this->post('/accounts/editstatus', ['status' => 'Тестовый'])
            ->assertRedirect('settings#tab-appearance')
            ->assertSessionHasErrors(['status' => __('users.status_moneys')]);

        $this->user->refresh();
        $this->assertNull($this->user->status);
        $this->assertSame(0, $this->user->money);
    }

    public function testEditColor(): void
    {
        $moneyBefore = $this->user->money;

        $response = $this->actingAs($this->user)
            ->post('/accounts/editcolor', ['color' => '#123456']);

        $response->assertRedirect('settings#tab-appearance');

        $this->user->refresh();

        $this->assertSame('#123456', $this->user->color);
        $this->assertSame($moneyBefore - (int) setting('editcolormoney'), $this->user->money);

        $response->assertSessionHas('success');
    }

    public function testEditColorWithInvalidValueFails(): void
    {
        $response = $this->actingAs($this->user)
            ->post('/accounts/editcolor', ['color' => 'not-a-color']);

        $this->user->refresh();
        $this->assertNull($this->user->color);

        $response->assertSessionHasErrors('color');
    }

    public function testEditColorKeepsInputOnError(): void
    {
        $response = $this->actingAs($this->user)
            ->post('/accounts/editcolor', ['color' => 'not-a-color']);

        $response->assertSessionHasInput('color', 'not-a-color');
    }

    public function testAppearanceResetWithoutPoints(): void
    {
        $this->user->update(['point' => 0, 'money' => 0, 'timebonus' => now(), 'color' => '#123456', 'status' => 'Тестовый']);

        $this->actingAs($this->user)->get('/settings')->assertOk()
            ->assertSee('accounts/editcolor')->assertSee('accounts/editstatus')
            ->assertSee(__('users.status_confirm_delete'))->assertSee(__('users.color_confirm_delete'));

        // Поменять без актива нельзя, убрать можно бесплатно
        $this->post('/accounts/editcolor', ['color' => '#654321'])->assertSessionHasErrors(['color' => __('users.color_points')]);
        $this->post('/accounts/editcolor', ['color' => ''])->assertSessionHasNoErrors();
        $this->post('/accounts/editstatus', ['status' => ''])->assertSessionHasNoErrors();

        $this->user->refresh();
        $this->assertNull($this->user->color);
        $this->assertNull($this->user->status);
        $this->assertSame(0, $this->user->money);

        $this->get('/settings')->assertOk()->assertDontSee('accounts/editcolor');
    }

    public function testApikeyCreate(): void
    {
        $response = $this->actingAs($this->user)
            ->post('/accounts/apikey', ['action' => 'create']);

        $response->assertRedirect('settings#tab-api');

        $this->user->refresh();
        $this->assertSame(32, strlen((string) $this->user->apikey));

        $response->assertSessionHas('success');
    }

    public function testApikeyDelete(): void
    {
        $this->user->update(['apikey' => str_repeat('a', 32)]);

        $response = $this->actingAs($this->user)
            ->post('/accounts/apikey', ['action' => 'delete']);

        $this->user->refresh();
        $this->assertNull($this->user->apikey);

        $response->assertSessionHas('success');
    }

    public function testEditPasswordEqualToLoginFails(): void
    {
        $this->actingAs($this->user)
            ->post('/accounts/editpassword', [
                'old_password'     => 'secret123',
                'new_password'     => 'account_user',
                'confirm_password' => 'account_user',
            ])
            ->assertRedirect('settings#tab-account')
            ->assertSessionHasErrors(['new_password' => __('users.login_different')]);

        $this->assertTrue(Hash::check('secret123', (string) $this->user->fresh()?->password));
    }

    public function testEditPasswordWithWrongOldPasswordFails(): void
    {
        $this->actingAs($this->user)
            ->post('/accounts/editpassword', [
                'old_password'     => 'wrong-password',
                'new_password'     => 'newsecret456',
                'confirm_password' => 'newsecret456',
            ])
            ->assertSessionHasErrors(['old_password' => __('users.password_not_different')]);

        $this->assertTrue(Hash::check('secret123', (string) $this->user->fresh()?->password));
    }

    public function testEditPassword(): void
    {
        $response = $this->actingAs($this->user)
            ->post('/accounts/editpassword', [
                'old_password'     => 'secret123',
                'new_password'     => 'newsecret456',
                'confirm_password' => 'newsecret456',
            ]);

        $response->assertRedirect('/');

        $this->user->refresh();
        $this->assertTrue(Hash::check('newsecret456', $this->user->password));

        $response->assertSessionHas('success');
    }
}
