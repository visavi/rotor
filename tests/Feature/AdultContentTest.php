<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AdultService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdultContentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->overrideSetting('app_installed', 1);
        $this->overrideSetting('adult_content', AdultService::ALL);
    }

    public function testGuestConfirmationIsKeptInCookie(): void
    {
        $this->from('/search')->post(route('adult'))
            ->assertRedirect('/search')
            ->assertCookie(AdultService::COOKIE, '1');
    }

    public function testUserConfirmationIsKeptInAccount(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('adult'))->assertCookieMissing(AdultService::COOKIE);

        $this->assertNotNull($user->refresh()->adult_at);
        $this->assertTrue(AdultService::confirmed());
    }

    public function testGuestCannotConfirmWhenOnlyUsersAllowed(): void
    {
        $this->overrideSetting('adult_content', AdultService::USERS);

        $this->post(route('adult'))->assertSessionHasErrors()->assertCookieMissing(AdultService::COOKIE);
        $this->actingAs(User::factory()->create())->post(route('adult'))->assertSessionHasNoErrors();
    }

    public function testNobodyConfirmsWhenDisabled(): void
    {
        foreach (['disabled', 'неизвестное значение'] as $mode) {
            $this->overrideSetting('adult_content', $mode);
            $user = User::factory()->create(['adult_at' => now()]);

            $this->actingAs($user)->post(route('adult'))->assertSessionHasErrors();
            $this->assertFalse(AdultService::confirmed());
        }
    }

    public function testAgeFromProfileIsRespected(): void
    {
        $cases = [
            [now()->subYears(18)->addDay()->format('d.m.Y'), true],
            [now()->subYears(18)->format('d.m.Y'), false],
            [null, false],
            ['', false],
            ['31.02.2015', false],
        ];

        foreach ($cases as [$birthday, $minor]) {
            $this->assertSame($minor, AdultService::isMinor(new User(['birthday' => $birthday])), (string) $birthday);
        }

        // Прежнее подтверждение не действует, если в анкете теперь меньше 18
        $user = User::factory()->create(['birthday' => $cases[0][0], 'adult_at' => now()]);
        $this->actingAs($user)->post(route('adult'))->assertSessionHasErrors();
        $this->assertFalse(AdultService::confirmed());
    }

    public function testSettingsRevokeAndKeepConfirmation(): void
    {
        $confirmedAt = now()->subYear()->startOfSecond();
        $user = User::factory()->create(['adult_at' => $confirmedAt]);
        $data = ['themes' => 'default', 'language' => 'ru', 'timezone' => 0];
        $data['themes'] = getAvailableThemes()[0];

        $this->actingAs($user)->get(route('settings'))->assertOk()->assertSee('name="adult"', false);

        // Без поля и с прежней галочкой дата не меняется
        $this->post(route('settings'), $data)->assertSessionHasNoErrors();
        $this->post(route('settings'), ['adult' => 1] + $data)->assertSessionHasNoErrors();
        $this->assertTrue($user->refresh()->adult_at?->equalTo($confirmedAt));

        $this->post(route('settings'), ['adult' => 0] + $data)->assertSessionHasNoErrors();
        $this->assertNull($user->refresh()->adult_at);

        $this->overrideSetting('adult_content', AdultService::DISABLED);
        $this->get(route('settings'))->assertOk()->assertDontSee('name="adult"', false);
        $this->post(route('settings'), ['adult' => 1] + $data)->assertSessionHasErrors('adult');
    }

    public function testApiSettingsShowConfirmation(): void
    {
        $user = User::factory()->create(['apikey' => Str::random(32), 'adult_at' => now()]);

        $response = $this->getJson('/api/user/settings', ['Authorization' => 'Bearer ' . $user->apikey])->assertOk();

        $this->assertStringContainsString('"adult":true', (string) $response->getContent());
    }

    public function testApiSettingsAreSavedWithKeptConfirmation(): void
    {
        // Приложение возвращает adult таким, каким получило, а 18+ на сайте уже выключили
        $user = User::factory()->create(['apikey' => Str::random(32), 'adult_at' => now()]);
        $this->overrideSetting('adult_content', AdultService::DISABLED);
        $headers = ['Authorization' => 'Bearer ' . $user->apikey];
        $settings = ['themes' => getAvailableThemes()[0], 'timezone' => 3, 'language' => 'ru', 'adult' => true];

        $this->patchJson('/api/user/settings', $settings, $headers)->assertOk();
        $this->assertNotNull($user->refresh()->adult_at);

        $user->update(['adult_at' => null]);
        $this->patchJson('/api/user/settings', $settings, $headers)->assertJsonValidationErrors('adult');
    }

    public function testMarkIsTakenFromFormWhenEnabled(): void
    {
        $mark = new Request(['adult' => 1]);

        $this->assertSame(['adult' => true], AdultService::field($mark));
        $this->assertSame(['adult' => false], AdultService::field(new Request(['adult' => 0])));
        $this->assertSame([], AdultService::field(new Request()));

        $this->overrideSetting('adult_content', AdultService::DISABLED);
        $this->assertSame([], AdultService::field($mark));
    }

    public function testSiteSettingIsSaved(): void
    {
        $this->actingAs(User::factory()->create(['level' => User::BOSS]));

        $this->get(route('admin.settings', ['act' => 'mains']))->assertOk()->assertSee('sets[adult_content]', false);
        $this->post(route('admin.settings', ['act' => 'mains']), ['sets' => ['adult_content' => 'users']])->assertSessionHas('success');
        $this->assertSame(AdultService::USERS, AdultService::mode());
    }
}
