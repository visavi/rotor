<?php

namespace Tests\Feature;

use App\Models\Dialogue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MessageControllerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private User $recipient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->overrideSetting('app_installed', 1);
        $this->overrideSetting('captcha_type', 'disable');
        $this->overrideSetting('comment_text_min', 5);
        $this->overrideSetting('comment_text_max', 1000);
        $this->overrideSetting('floodstime', 0);

        $this->user = User::factory()->create(['login' => 'sender', 'point' => 1000, 'timebonus' => now()]);
        $this->recipient = User::factory()->create(['login' => 'recipient']);
    }

    public function testSendMessage(): void
    {
        $this->actingAs($this->user)
            ->post('/messages/send?user=recipient', ['msg' => '<p>Привет, как дела?</p>'])
            ->assertRedirect('messages/talk/recipient')
            ->assertSessionHas('success');

        $this->assertDatabaseHas('dialogues', [
            'user_id'   => $this->recipient->id,
            'author_id' => $this->user->id,
        ]);
    }

    public function testSendCountsTextWithoutTags(): void
    {
        $this->actingAs($this->user)
            ->post('/messages/send?user=recipient', ['msg' => '<p><strong>Хай</strong></p>'])
            ->assertRedirect('messages/talk/recipient')
            ->assertSessionHasErrors(['msg' => __('validator.length_min', ['length' => 5])]);

        $this->assertDatabaseCount('messages', 0);
    }

    public function testSendToYourselfFails(): void
    {
        $this->actingAs($this->user)
            ->post('/messages/send?user=sender', ['msg' => 'Письмо самому себе'])
            ->assertSessionHasErrors(['msg' => __('messages.send_yourself')]);

        $this->assertDatabaseCount('messages', 0);
    }

    public function testSendToUnknownUserReturns404(): void
    {
        $this->actingAs($this->user)
            ->post('/messages/send?user=nobody', ['msg' => 'Есть кто-нибудь?'])
            ->assertNotFound();
    }

    public function testArrayFieldsDoNotCrash(): void
    {
        $this->actingAs($this->user)
            ->post('/messages/send?user[]=recipient', ['msg' => 'Есть кто-нибудь?'])
            ->assertNotFound();

        $this->actingAs($this->user)
            ->post('/messages/send?user=recipient', ['msg' => ['Привет, как дела?']])
            ->assertSessionHasErrors('msg');
    }

    public function testCaptchaIsRequiredWithLowActivity(): void
    {
        $this->overrideSetting('captcha_type', 'graphical');
        $this->user->update(['point' => 0]);

        $this->actingAs($this->user)
            ->post('/messages/send?user=recipient', ['msg' => 'Сообщение без капчи'])
            ->assertSessionHasErrors(['protect' => __('validator.captcha')]);

        $this->assertDatabaseCount('messages', 0);
    }

    public function testIndexShowsUnreadCountNextToName(): void
    {
        // Прочитанное и своё письма в счётчик не входят
        $this->user->sendMessage($this->recipient, 'Прочитанное сообщение');
        Dialogue::query()->where('user_id', $this->user->id)->update(['reading' => 1]);
        $this->recipient->sendMessage($this->user, 'Свой ответ');

        $this->user->sendMessage($this->recipient, 'Первое новое');
        $this->user->sendMessage($this->recipient, 'Второе новое');

        foreach (range(1, 3) as $number) {
            $this->user->sendMessage(null, 'Уведомление ' . $number);
        }

        $response = $this->actingAs($this->user)->get('/messages')->assertOk();

        $counts = $response->viewData('messages')->pluck('unread_count', 'author_id');
        $this->assertEquals(2, $counts[$this->recipient->id]);
        $this->assertEquals(3, $counts[0]);

        // Число стоит в шапке, до превью: превью обрезается по высоте вместе со всем, что внутри
        $badge = '<span class="badge bg-info" title="' . __('messages.new') . '">';
        $response->assertSeeInOrder([
            'dialogue-head', $badge . '3</span>', 'dialogue-preview',
            'dialogue-head', $badge . '2</span>', 'dialogue-preview',
        ], false);
    }

    public function testIndexHidesCountWhenAllRead(): void
    {
        $this->user->sendMessage(null, 'Прочитанное уведомление');
        Dialogue::query()->where('user_id', $this->user->id)->update(['reading' => 1]);

        $this->actingAs($this->user)
            ->get('/messages')
            ->assertOk()
            ->assertSee('Прочитанное уведомление')
            ->assertDontSee('title="' . __('messages.new') . '"', false);
    }

    public function testDeleteDialogue(): void
    {
        $this->user->sendMessage($this->recipient, 'Входящее сообщение');
        Dialogue::query()->where('user_id', $this->user->id)->update(['reading' => 1]);

        $this->actingAs($this->user)
            ->delete('/messages/delete/' . $this->recipient->id)
            ->assertRedirect('messages?page=1')
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('dialogues', ['user_id' => $this->user->id, 'author_id' => $this->recipient->id]);
    }

    public function testDeleteDialogueWithSeveralMessages(): void
    {
        $this->user->sendMessage($this->recipient, 'Первое сообщение');
        $this->recipient->sendMessage($this->user, 'Второе сообщение');
        Dialogue::query()->where('user_id', $this->user->id)->update(['reading' => 1]);

        $this->actingAs($this->user)
            ->delete('/messages/delete/' . $this->recipient->id)
            ->assertRedirect('messages?page=1')
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('dialogues', ['user_id' => $this->user->id, 'author_id' => $this->recipient->id]);
    }

    public function testDeleteWithUnreadMessagesFails(): void
    {
        $this->user->sendMessage($this->recipient, 'Непрочитанное сообщение');

        $this->actingAs($this->user)
            ->delete('/messages/delete/' . $this->recipient->id)
            ->assertSessionHasErrors();

        $this->assertSame(__('messages.unread_messages'), session('errors')->first());
        $this->assertTrue(Dialogue::query()->where('user_id', $this->user->id)->exists());
    }

    public function testDeleteEmptyDialogueFails(): void
    {
        $this->actingAs($this->user)
            ->delete('/messages/delete/' . $this->recipient->id)
            ->assertSessionHasErrors();

        $this->assertSame(__('messages.empty_dialogue'), session('errors')->first());
    }

    public function testCaptchaIsForNewcomersNotForAdministration(): void
    {
        $this->overrideSetting('privatprotect', 50);
        $this->overrideSetting('captcha_type', 'graphical');
        $payload = ['msg' => '<p>Привет, как дела?</p>'];

        $newcomer = User::factory()->create(['point' => 10, 'timebonus' => now()]);
        $this->actingAs($newcomer)->get('/messages/talk/recipient')->assertSee('name="protect"', false);
        $this->post('/messages/send?user=recipient', $payload)->assertSessionHasErrors('protect');

        $admin = User::factory()->admin()->create(['point' => 10, 'timebonus' => now()]);
        $this->actingAs($admin)->get('/messages/talk/recipient')->assertDontSee('name="protect"', false);
        $this->post('/messages/send?user=recipient', $payload)->assertSessionHasNoErrors();
    }
}
