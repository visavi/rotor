<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\MessageRequest;
use App\Models\Dialogue;
use App\Models\File;
use App\Models\Flood;
use App\Models\Message;
use App\Models\User;
use App\Services\DialogueService;
use App\Services\SearchService;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class MessageController extends Controller
{
    /**
     * Главная страница
     */
    public function index(#[CurrentUser] User $me): View
    {
        $lastMessage = Dialogue::query()
            ->select(
                'author_id',
                DB::raw('max(message_id) as message_id'),
                DB::raw('sum(case when reading then 0 else 1 end) as unread_count')
            )
            ->where('user_id', $me->id)
            ->groupBy('author_id');

        $messages = Message::query()
            ->select('d.*', 'm.text', 'd2.unread_count', 'd3.reading as recipient_read')
            ->from('messages as m')
            ->join('dialogues as d', 'd.message_id', 'm.id')
            ->joinSub($lastMessage, 'd2', static function (JoinClause $join) {
                $join->on('d.message_id', 'd2.message_id');
            })
            ->leftJoin('dialogues as d3', function ($join) {
                $join->on('d.user_id', 'd3.author_id')
                    ->whereColumn('d.message_id', 'd3.message_id');
            })
            ->where('d.user_id', $me->id)
            ->with('author')
            ->orderByDesc('d.created_at')
            ->orderByDesc('d.id')
            ->paginate(setting('privatpost'));

        return view('messages/index', compact('messages'));
    }

    /**
     * Диалог
     */
    public function talk(
        string $login,
        Request $request,
        DialogueService $dialogueService,
        #[CurrentUser] User $me
    ): View|RedirectResponse {
        $user = $this->interlocutor($login);

        if ($user->id === $me->id) {
            abort(200, __('messages.empty_dialogue'));
        }

        // Ссылка на сообщение из поиска и списка файлов: открывается страница, где оно стоит
        $messageId = $request->integer('mid');
        $page = $messageId ? $dialogueService->page($me, $user->id, $messageId, (int) setting('privatpost')) : null;

        if ($page) {
            return redirect()
                ->route('messages.talk', ['login' => $login, 'page' => $page])
                ->withFragment('message-' . $messageId);
        }

        $messages = Message::query()
            ->select('d.*', 'm.id', 'm.text', 'd2.reading as recipient_read')
            ->from('messages as m')
            ->join('dialogues as d', 'd.message_id', 'm.id')
            ->leftJoin('dialogues as d2', function ($join) {
                $join->on('d.user_id', 'd2.author_id')
                    ->whereColumn('d.message_id', 'd2.message_id');
            })
            ->where('d.user_id', $me->id)
            ->where('d.author_id', $user->id)
            ->orderByDesc('d.created_at')
            ->orderByDesc('d.id')
            ->with('user', 'author', 'files')
            ->paginate(setting('privatpost'));

        Dialogue::query()
            ->where('user_id', $me->id)
            ->where('author_id', $user->id)
            ->where('reading', 0)
            ->update(['reading' => 1]);

        $files = File::query()
            ->pending(Message::$morphName, $me->id)
            ->ordered()
            ->get();

        $countMessages = $me->getCountNewMessages();
        $view = $user->id ? 'messages/talk' : 'messages/talk_system';

        return view($view, compact('messages', 'user', 'login', 'files', 'countMessages'));
    }

    /**
     * Поиск по всем диалогам или по одному, если передан login
     */
    public function search(Request $request, DialogueService $dialogueService, #[CurrentUser] User $me): View
    {
        $query = SearchService::query($request);
        $words = DialogueService::words($query);

        $login = $request->input('login');
        $login = is_string($login) && $login !== '' ? $login : null;
        $user = $login !== null ? $this->interlocutor($login) : null;

        $messages = $words
            ? $dialogueService->search($me, $words, $user?->id, (int) setting('privatpost'))->withQueryString()
            : null;

        // Собеседники — только в общем поиске и над первой страницей
        $users = $messages && ! $user && $messages->currentPage() === 1
            ? $dialogueService->interlocutors($me, $words)
            : new Collection();

        return view('messages/search', compact('query', 'words', 'login', 'user', 'messages', 'users'));
    }

    /**
     * Файлы диалога
     */
    public function files(
        string $login,
        Request $request,
        DialogueService $dialogueService,
        #[CurrentUser] User $me
    ): View {
        $user = $this->interlocutor($login);
        $counts = $dialogueService->countFiles($me, $user->id);

        // Без выбора открывается первая непустая вкладка
        $type = $request->input('type');

        if (! is_string($type) || ! isset($counts[$type])) {
            $type = (string) (array_key_first(array_filter($counts)) ?? 'media');
        }

        $files = $dialogueService->files($me, $user->id, $type)->withQueryString();

        return view('messages/files', compact('user', 'login', 'counts', 'type', 'files'));
    }

    /**
     * Отправка сообщений
     */
    public function send(MessageRequest $request, Flood $flood, #[CurrentUser] User $me): RedirectResponse
    {
        $user = $request->recipient();

        if (! $user) {
            abort(404, __('validator.user'));
        }

        $message = $user->sendMessage($me, $request->validated('msg'));

        File::query()
            ->pending(Message::$morphName, $me->id)
            ->update(['relate_id' => $message->id]);

        $flood->saveState();

        return redirect('messages/talk/' . $user->login)
            ->with('success', __('messages.success_sent'));
    }

    /**
     * Удаление переписки
     */
    public function delete(int $uid, Request $request, #[CurrentUser] User $me): RedirectResponse
    {
        $page = $request->integer('page', 1);

        $dialogues = Dialogue::query()
            ->where('user_id', $me->id)
            ->where('author_id', $uid)
            ->get();

        // Непрочитанные удалять нельзя: иначе сообщение исчезнет, не дойдя до адресата
        $error = match (true) {
            $dialogues->isEmpty()          => __('messages.empty_dialogue'),
            $me->getCountNewMessages() > 0 => __('messages.unread_messages'),
            default                        => null,
        };

        if ($error) {
            return redirect('messages?page=' . $page)
                ->withErrors($error);
        }

        foreach ($dialogues as $dialogue) {
            $dialogue->delete();
        }

        return redirect('messages?page=' . $page)
            ->with('success', __('messages.success_deleted'));
    }

    /**
     * New messages
     */
    public function newMessages(Request $request, #[CurrentUser] User $me): Response
    {
        if (! $request->ajax()) {
            return redirect()->route('home');
        }

        $countMessages = Dialogue::query()
            ->where('user_id', $me->id)
            ->where('reading', 0)
            ->count();

        if ($countMessages) {
            $dialogues = Dialogue::query()
                ->select(
                    'author_id',
                    DB::raw('max(created_at) as last_created_at')
                )
                ->selectRaw('count(*) as cnt')
                ->where('user_id', $me->id)
                ->where('reading', 0)
                ->with('author')
                ->groupBy('author_id')
                ->orderByDesc('last_created_at')
                ->limit(3)
                ->get();

            if ($dialogues->isNotEmpty()) {
                $view = view('messages/_new', compact('dialogues'))->render();

                return response()->json([
                    'success'       => true,
                    'dialogues'     => $view,
                    'countMessages' => $countMessages,
                ]);
            }
        }

        return response()->json(['success' => false]);
    }

    /**
     * Собеседник по логину, по id — удалённый пользователь, 0 — система
     */
    private function interlocutor(string $login): User
    {
        return is_numeric($login)
            ? (new User())->setAttribute('id', $login)
            : User::findByLoginOrFail($login);
    }
}
