<?php

namespace Tests\Feature\Api;

use App\Http\Resources\CommentResource;
use App\Models\Ban;
use App\Models\Comment;
use App\Models\File;
use App\Models\Message;
use App\Models\User;
use App\Services\UserService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->overrideSetting('app_installed', 1);
    }

    public function testHiddenBlockIsShownWithToken(): void
    {
        $comment = Comment::factory()->create(['text' => '<div class="hidden"><p>Секрет</p></div>']);

        $this->assertStringNotContainsString('Секрет', (string) $this->getJson('/api/comments/' . $comment->id)->assertOk()->json('data.text'));
        $this->assertStringContainsString('Секрет', (string) $this->getJson('/api/comments/' . $comment->id, $this->bearer($this->user()))->json('data.text'));
    }

    public function testClosedSiteAndProfileAreNotForBannedOrPended(): void
    {
        $this->overrideSetting('email_mode', UserService::EMAIL_CONFIRM);
        $pended = $this->user(User::PENDED);

        $this->patchJson('/api/user', ['name' => 'Реклама'], $this->bearer($pended))->assertForbidden();

        $this->overrideSetting('closedsite', 1);
        $this->getJson('/api/user', $this->bearer($pended))->assertOk();
        $this->getJson('/api/users', $this->bearer($pended))->assertForbidden();
        $this->getJson('/api/users', $this->bearer($this->user(User::BANNED)))->assertForbidden();
    }

    public function testBlankTokenDoesNotMatchRevokedOne(): void
    {
        // MySQL считает '' и ' ' равными: гость входил под тем, кто удалил токен
        User::factory()->create(['apikey' => '']);

        $this->getJson('/api/user', ['Authorization' => 'Bearer  ,x'])->assertUnauthorized();
        $this->getJson('/api/feed', ['Authorization' => 'Bearer  ,x'])->assertUnauthorized();
    }

    public function testSiteClosedForGuests(): void
    {
        $this->overrideSetting('closedsite', 1);
        $user = $this->user();

        $this->getJson('/api/users')->assertForbidden();
        $this->getJson('/api/users', ['Authorization' => 'Bearer ' . str_repeat('x', 32)])->assertForbidden();
        $this->getJson('/api/users', $this->bearer($user))->assertOk();
        $this->getJson('/api/config')->assertOk();
        $this->postJson('/api/auth', ['login' => $user->login, 'password' => 'wrong'])->assertUnauthorized();
    }

    public function testSiteClosedForEveryone(): void
    {
        $this->overrideSetting('closedsite', 2);

        $this->getJson('/api/users', $this->bearer($this->user()))->assertForbidden();
        $this->getJson('/api/users', $this->bearer($this->user(User::ADMIN)))->assertOk();
    }

    public function testBannedIpIsRejected(): void
    {
        Ban::query()->create(['ip' => getIp(), 'created_at' => now()]);

        $this->getJson('/api/users')->assertTooManyRequests();
    }

    public function testPendedUserOnlySeesProfile(): void
    {
        $this->overrideSetting('email_mode', UserService::EMAIL_CONFIRM);
        $pended = $this->user(User::PENDED);
        $victim = User::factory()->create();

        $this->getJson('/api/user', $this->bearer($pended))->assertOk();
        $this->postJson('/api/talk/' . $victim->login, ['text' => '<p>Реклама</p>'], $this->bearer($pended))->assertForbidden();
        $this->assertDatabaseCount('messages', 0);
    }

    public function testComplaintOnlyFromOwnDialogue(): void
    {
        $recipient = $this->user();
        $message = $recipient->sendMessage(User::factory()->create(), 'Личное');
        $data = ['type' => Message::$morphName, 'id' => $message->id];

        $this->postJson('/api/complaint', $data, $this->bearer($this->user()))->assertNotFound();
        $this->assertDatabaseCount('spam', 0);

        $this->postJson('/api/complaint', $data, $this->bearer($recipient))->assertSuccessful();
    }

    public function testRecipientCannotAttachFileToMessage(): void
    {
        $recipient = $this->user();
        $message = $recipient->sendMessage(User::factory()->create(), 'Личное');

        $this->postJson('/api/files', [
            'type' => Message::$morphName,
            'id'   => $message->id,
            'file' => UploadedFile::fake()->image('photo.jpg', 200, 200),
        ], $this->bearer($recipient))->assertForbidden();

        $this->assertSame(0, File::query()->count());
    }

    public function testHiddenBlockIsNotGivenToGuest(): void
    {
        $comment = Comment::factory()->create(['text' => '<p>Видно</p><div class="hidden"><p>Секрет</p></div>']);

        $this->assertStringNotContainsString('Секрет', CommentResource::make($comment)->toArray(request())['text']);
        $this->assertSame('Видно', truncateDescription($comment->text));

        $this->actingAs(User::factory()->create());
        $this->assertStringContainsString('Секрет', CommentResource::make($comment)->toArray(request())['text']);
    }

    private function user(string $level = User::USER): User
    {
        return User::factory()->create(['level' => $level, 'apikey' => Str::random(32)]);
    }

    private function bearer(User $user): array
    {
        return ['Authorization' => 'Bearer ' . $user->apikey];
    }
}
