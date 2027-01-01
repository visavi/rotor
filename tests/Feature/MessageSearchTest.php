<?php

namespace Tests\Feature;

use App\Models\Dialogue;
use App\Models\File;
use App\Models\Message;
use App\Models\User;
use App\Services\DialogueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MessageSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $me;

    private User $friend;

    private User $stranger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->overrideSetting('app_installed', 1);
        $this->overrideSetting('privatpost', 2);

        $this->me = User::factory()->create(['login' => 'searcher', 'timebonus' => now()]);
        $this->friend = User::factory()->create(['login' => 'friend', 'name' => 'Данила']);
        $this->stranger = User::factory()->create(['login' => 'stranger', 'name' => 'Регина']);
    }

    public function testSearchCoversAllDialoguesOrOne(): void
    {
        $this->talk($this->friend, '<p>Пришли договор завтра</p>');
        $this->talk($this->stranger, '<p>Договор подписан</p>');
        $this->talk($this->stranger, '<p>Просто привет</p>');

        $this->search(['query' => 'договор'])
            ->assertSee('<mark>договор</mark> завтра', false)
            ->assertSee('<mark>Договор</mark> подписан', false)
            ->assertDontSee('Просто привет');

        $this->search(['query' => 'договор', 'login' => 'friend'])
            ->assertSee('завтра')
            ->assertDontSee('подписан');
    }

    public function testAllWordsAreRequired(): void
    {
        $this->talk($this->friend, '<p>Договор лежит на <b>столе</b></p>');
        $this->talk($this->friend, '<p>Договор потерян</p>');

        $this->search(['query' => 'столе договор'])
            ->assertSee('лежит')
            ->assertDontSee('потерян');
    }

    public function testForeignAndDeletedMessagesAreNotFound(): void
    {
        $this->friend->sendMessage($this->stranger, '<p>Чужой секрет</p>');
        $this->talk($this->friend, '<p>Удалённый секрет</p>');
        Dialogue::query()->where('user_id', $this->me->id)->get()->each->delete();

        $this->search(['query' => 'секрет'])
            ->assertSee(__('main.empty_found'))
            ->assertDontSee('Чужой')
            ->assertDontSee('Удалённый');
    }

    #[DataProvider('markupProvider')]
    public function testMarkupIsNotSearched(string $query, int $found): void
    {
        $this->talk($this->friend, '<p><strong>Жирный</strong> текст <a href="https://example.com/page">ссылка Link</a> A &amp; B 50% "цитата" 1 &lt; 2</p>');

        $words = DialogueService::words($query);
        $total = $words ? app(DialogueService::class)->search($this->me, $words, null, 10)->total() : 0;

        $this->assertSame($found, $total);
    }

    public static function markupProvider(): array
    {
        return [
            'имя тега'          => ['strong', 0],
            'адрес ссылки'      => ['example.com', 0],
            'латиница в тексте' => ['link', 1],
            'амперсанд'         => ['A & B', 1],
            'кавычки'           => ['"цитата"', 1],
            'код кавычки'       => ['34', 0],
            'код амперсанда'    => ['amp', 0],
            'скобка'            => ['1 <', 1],
            'битая кодировка'   => ["\xff\xfe\xfa", 0],
            'процент буквально' => ['50%', 1],
            'процент не маска'  => ['Жир%ный', 0],
            'спецсимволы'       => ['(link', 0],
        ];
    }

    public function testInterlocutorIsFoundByName(): void
    {
        $this->talk($this->friend, '<p>Привет</p>');

        // С Региной переписки нет — в результатах её быть не должно
        $this->search(['query' => 'данил'])->assertSee(route('messages.talk', ['login' => 'friend']));
        $this->search(['query' => 'регин'])->assertSee(__('main.empty_found'));
    }

    public function testBadQueryIsNotSearched(): void
    {
        $this->search(['query' => 'я'])->assertSee(__('messages.search_hint', ['count' => 2]));
        $this->search(['query' => ['a' => 'b'], 'login' => ['c']])->assertSee(__('messages.search_hint', ['count' => 2]));
    }

    public function testExcerptIsEscapedAndCut(): void
    {
        $html = '<p>' . str_repeat('начало ', 50) . '</p><p>вот &lt;script&gt; слово</p>' . str_repeat(' конец', 80);
        $excerpt = (string) DialogueService::excerpt($html, ['слово']);

        $this->assertStringContainsString('&lt;script&gt; <mark>слово</mark> конец', $excerpt);
        $this->assertStringStartsWith('…', $excerpt);
        $this->assertStringEndsWith('…', $excerpt);
    }

    public function testMessageLinkOpensItsPage(): void
    {
        $first = $this->talk($this->friend, '<p>Первое</p>');

        for ($i = 0; $i < 4; $i++) {
            $this->talk($this->friend, '<p>Следующее</p>');
        }

        // По два на странице, новые сверху: первое из пяти — на третьей
        $this->actingAs($this->me)
            ->get(route('messages.talk', ['login' => 'friend', 'mid' => $first->id]))
            ->assertRedirect(route('messages.talk', ['login' => 'friend', 'page' => 3]) . '#message-' . $first->id);

        $this->get(route('messages.talk', ['login' => 'friend', 'page' => 3]))
            ->assertOk()
            ->assertSee('id="message-' . $first->id . '"', false);

        // Сообщения в этом диалоге нет — открывается сам диалог
        $this->get(route('messages.talk', ['login' => 'stranger', 'mid' => $first->id]))->assertOk();
    }

    public function testFilesAreSplitByType(): void
    {
        $message = $this->talk($this->friend, '<p>Файлы</p>');
        $this->file($message, 'photo.gif');
        $this->file($message, 'clip.mp4');
        $this->file($message, 'song.mp3');
        $this->file($message, 'contract.pdf');
        $this->file($message, 'noext', null);

        $foreign = $this->friend->sendMessage($this->stranger, '<p>Чужое</p>');
        $this->file($foreign, 'foreign.pdf');

        $this->actingAs($this->me);

        $this->get(route('messages.files', ['login' => 'friend']))
            ->assertOk()
            ->assertViewHas('counts', ['media' => 3, 'files' => 2])
            ->assertSee('photo.gif')
            ->assertSee('clip.mp4')
            ->assertSee('<audio src="/uploads/messages/song.mp3"', false)
            ->assertDontSee('contract.pdf');

        $this->get(route('messages.files', ['login' => 'friend', 'type' => 'files']))
            ->assertSee('contract.pdf')
            ->assertSee('noext')
            ->assertSee(route('messages.talk', ['login' => 'friend', 'mid' => $message->id]))
            ->assertDontSee('foreign.pdf')
            ->assertDontSee('song.mp3');

        $this->get(route('messages.files', ['login' => 'stranger']))->assertSee(__('messages.empty_files'));
    }

    public function testFirstNotEmptyTabIsOpened(): void
    {
        $this->file($this->talk($this->friend, '<p>Файл</p>'), 'contract.pdf');

        $this->actingAs($this->me)
            ->get(route('messages.files', ['login' => 'friend', 'type' => ['x']]))
            ->assertViewHas('type', 'files');
    }

    public function testSystemDialogueIsSearched(): void
    {
        $this->me->sendMessage(null, '<p>Системное уведомление</p>');

        $this->search(['query' => 'уведомл', 'login' => '0'])->assertSee('<mark>уведомл</mark>ение', false);
        $this->get(route('messages.talk', ['login' => '0']))->assertOk();
    }

    public function testGuestHasNoAccess(): void
    {
        $this->get(route('messages.search'))->assertDontSee(__('messages.search'));
        $this->get(route('messages.files', ['login' => 'friend']))->assertDontSee(__('messages.files_media'));
    }

    private function talk(User $from, string $text): Message
    {
        return $this->me->sendMessage($from, $text);
    }

    private function search(array $params): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->me)->get(route('messages.search', $params))->assertOk();
    }

    private function file(Message $message, string $name, ?string $extension = ''): void
    {
        File::factory()->create([
            'relate_type' => Message::$morphName,
            'relate_id'   => $message->id,
            'name'        => $name,
            'path'        => '/uploads/messages/' . $name,
            'extension'   => $extension === '' ? pathinfo($name, PATHINFO_EXTENSION) : $extension,
        ]);
    }
}
